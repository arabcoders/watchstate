<?php

declare(strict_types=1);

namespace App\Libs\Mappers\Import;

use App\Libs\Config;
use App\Libs\Container;
use App\Libs\Database\DatabaseInterface as iDB;
use App\Libs\Database\DBLayer;
use App\Libs\Entity\StateInterface as iState;
use App\Libs\Guid;
use App\Libs\Mappers\ImportInterface;
use App\Libs\Message;
use App\Libs\Options;
use App\Libs\UserContext;
use App\Listeners\ProcessProgressEvent;
use App\Model\Events\EventsRepository;
use App\Model\Events\EventsTable;
use App\Model\Events\EventStatus;
use Closure;
use DateTimeInterface as iDate;
use Monolog\Level;
use PDOException;
use Psr\Log\LoggerInterface as iLogger;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheInterface as iCache;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use Throwable;

/**
 * DirectMapper Class.
 *
 * This class is alternative implementation of the ImportInterface.
 * The difference between this and the MemoryMapper is that this mapper uses direct 1:1 database mapping.
 * Which leads to less memory usage overall and slower performance. This mapper should only be used when memory is a concern.
 * The only thing kept in memory is the list of pointers to the database objects.
 *
 * @implements ImportInterface
 */
class DirectMapper implements ImportInterface
{
    /**
     * @var array<int,int> List used objects.
     */
    protected array $objects = [];

    /**
     * @var array<array-key,int> List of pointers.
     */
    protected array $pointers = [];

    /**
     * @var array<int,int> List changed entities.
     */
    protected array $changed = [];

    /**
     * @var array<array-key,array<string,int>> List of actions performed.
     */
    protected array $actions = [
        iState::TYPE_MOVIE => ['added' => 0, 'updated' => 0, 'failed' => 0],
        iState::TYPE_EPISODE => ['added' => 0, 'updated' => 0, 'failed' => 0],
    ];

    /**
     * @var array<string,mixed> Mapper options.
     */
    protected array $options = [];

    /**
     * @var array<string,iState> List of items with play progress.
     */
    protected array $progressItems = [];

    /**
     * @var UserContext|null The User Context
     */
    protected ?UserContext $userContext = null;

    /**
     * @var array<array-key,string>|null Cached default diff keys.
     */
    private ?array $defaultDiffKeys = null;

    /** @var array<int,array<string,mixed>> */
    private array $batchRows = [];

    /**
     * @var array<string,bool> Keys that require pointer refresh.
     */
    private array $pointerChangeKeys = [
        iState::COLUMN_PARENT => true,
        iState::COLUMN_GUIDS => true,
        iState::COLUMN_SEASON => true,
        iState::COLUMN_EPISODE => true,
        iState::COLUMN_TYPE => true,
    ];

    private ?int $progressThreshold = null;

    private ?int $progressMinThreshold = null;

    private ?int $progressMinimum = null;

    /**
     * Class constructor.
     *
     * @param iLogger $logger The logger instance.
     * @param iDB $db The database instance.
     * @param iCache $cache The cache instance.
     */
    public function __construct(
        protected iLogger $logger,
        protected iDB $db,
        protected iCache $cache,
    ) {}

    /**
     * @inheritdoc
     */
    public function withDB(iDB $db): self
    {
        $instance = clone $this;
        $instance->db = $db;
        return $instance;
    }

    /**
     * @inheritdoc
     */
    public function withCache(iCache $cache): self
    {
        $instance = clone $this;
        $instance->cache = $cache;
        return $instance;
    }

    /**
     * @inheritdoc
     */
    public function withLogger(iLogger $logger): self
    {
        $instance = clone $this;
        $instance->logger = $logger;
        return $instance;
    }

    /**
     * @inheritdoc
     */
    public function getOptions(array $options = []): array
    {
        return $this->options;
    }

    /**
     * @inheritdoc
     */
    public function setOptions(array $options = []): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function withOptions(array $options = []): static
    {
        $instance = clone $this;
        $instance->options = $options;
        return $instance;
    }

    /**
     * @inheritdoc
     */
    public function withUserContext(UserContext $userContext): static
    {
        $instance = clone $this;
        $instance->userContext = $userContext;
        return $instance;
    }

    /**
     * @inheritdoc
     */
    public function loadData(?iDate $date = null): self
    {
        $opts = [
            'class' => $this->options['class'] ?? null,
            'fields' => [
                iState::COLUMN_ID,
                iState::COLUMN_TYPE,
                iState::COLUMN_PARENT,
                iState::COLUMN_GUIDS,
                iState::COLUMN_SEASON,
                iState::COLUMN_EPISODE,
            ],
            Options::AFTER => $date,
        ];

        foreach ($this->db->fetch($opts) as $entity) {
            $pointer = $entity->id;

            if (null !== ($this->objects[$pointer] ?? null)) {
                continue;
            }

            $this->objects[$pointer] = $pointer;
            $this->addPointers($entity, $pointer, true);
        }

        $this->logger->info("Preloaded '{pointers}' pointers into memory for '{identity.user}'.", [
            'mapper' => after_last(self::class, '\\'),
            'pointers' => number_format(count($this->pointers)),
            'identity' => [
                'user' => $this->userContext->name ?? 'main',
            ],
        ]);

        return $this;
    }

    /**
     * Add new item to the mapper.
     *
     * @param iState $entity The entity to add.
     * @param array $opts Additional options.
     *
     * @return self
     */
    private function addNewItem(iState $entity, array $opts = []): self
    {
        $inDryRunMode = $this->inDryRunMode();

        if (true === (bool) ag($opts, Options::IMPORT_METADATA_ONLY)) {
            $this->actions[$entity->type]['failed']++;
            Message::increment("{$entity->via}.{$entity->type}.failed");

            $this->logger->notice(
                "[N] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', not found locally and backend set as metadata source only.",
                [
                    'mapper' => after_last(self::class, '\\'),
                    'operation' => 'mapper.new',
                    'error' => 'metadata_source_only',
                    'metaOnly' => true,
                    'history' => [
                        'id' => $entity->id ?? 'New',
                        'title' => $entity->getName(),
                    ],
                    'data' => $entity->getAll(),
                    'identity' => [
                        'backend' => $entity->via,
                        'user' => $this->userContext->name ?? 'main',
                    ],
                ],
            );

            return $this;
        }

        try {
            if ($this->inTraceMode()) {
                $data = $entity->getAll();
                unset($data['id']);
                $data[iState::COLUMN_UPDATED] = make_date($data[iState::COLUMN_UPDATED]);
                $data[iState::COLUMN_WATCHED] = 0 === $data[iState::COLUMN_WATCHED] ? 'No' : 'Yes';
                if ($entity->isMovie()) {
                    unset($data[iState::COLUMN_SEASON], $data[iState::COLUMN_EPISODE], $data[iState::COLUMN_PARENT]);
                }
            } else {
                $data = [
                    iState::COLUMN_META_DATA => [
                        $entity->via => [
                            iState::COLUMN_ID => ag($entity->getMetadata($entity->via), iState::COLUMN_ID),
                            iState::COLUMN_UPDATED => make_date($entity->updated),
                            iState::COLUMN_GUIDS => $entity->getGuids(),
                            iState::COLUMN_PARENT => $entity->getParentGuids(),
                        ],
                    ],
                ];
            }

            if (true === $inDryRunMode) {
                $entity->id = random_int((int) (PHP_INT_MAX / 2), PHP_INT_MAX);
            } else {
                $now = time();
                $entity->created_at = $now;
                $entity->updated_at = $now;
                $entity = $this->db->insert($entity, $opts);
                $onStateUpdate = ag($opts, Options::STATE_UPDATE_EVENT, null);
                if (null !== $onStateUpdate && true === $entity->isWatched()) {
                    $onStateUpdate($entity);
                }
            }

            $this->logger->notice("[N] Added '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'.", [
                'mapper' => after_last(self::class, '\\'),
                'history' => [
                    'id' => $entity->id ?? 'New',
                    'title' => $entity->getName(),
                ],
                'metadata' => $data,
                'identity' => [
                    'user' => $this->userContext->name ?? 'main',
                    'backend' => $entity->via,
                ],
            ]);

            $this->addPointers($entity, $entity->id);

            if (null === ($this->changed[$entity->id] ?? null)) {
                $this->actions[$entity->type]['added']++;
                Message::increment("{$entity->via}.{$entity->type}.added");
            }

            $this->changed[$entity->id] = $this->objects[$entity->id] = $entity->id;

            if (false === $inDryRunMode && $entity->hasPlayProgress()) {
                $itemId = r('{type}://{id}:{tainted}@{backend}', [
                    'type' => $entity->type,
                    'backend' => $entity->via,
                    'tainted' => 'untainted',
                    'id' => ag($entity->getMetadata($entity->via), iState::COLUMN_ID, '??'),
                ]);
                $this->progressItems[$itemId] = $entity;
                if (null !== ($onProgressUpdate = ag($opts, Options::STATE_PROGRESS_EVENT, null))) {
                    $onProgressUpdate($entity);
                }
            }
        } catch (PDOException|Throwable $e) {
            if (true === $this->rethrowLock($e, $opts)) {
                throw $e;
            }

            $this->actions[$entity->type]['failed']++;
            Message::increment("{$entity->via}.{$entity->type}.failed");
            $this->logger->error(
                ...lw(
                    message: "[N] Failed to add '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'. {exception.message}",
                    context: [
                        'mapper' => after_last(self::class, '\\'),
                        'history' => [
                            'id' => $entity->id ?? 'New',
                            'title' => $entity->getName(),
                        ],
                        'state' => $entity->getAll(),
                        'identity' => [
                            'user' => $this->userContext->name ?? 'main',
                            'backend' => $entity->via,
                        ],
                        ...exception_log($e),
                    ],
                    e: $e,
                ),
            );
        }

        return $this;
    }

    /**
     * Handle tainted entities.
     *
     * @param iState $local The local entity.
     * @param iState $entity The entity to handle.
     * @param array $opts Additional options.
     *
     * @return self
     */
    private function handleTainted(iState $local, iState $entity, array $opts = []): self
    {
        $metadataOnly = true === (bool) ag($opts, Options::IMPORT_METADATA_ONLY);
        $inDryRunMode = $this->inDryRunMode();
        $writer = ag($opts, Options::LOG_TO_WRITER, null);
        $keys = [iState::COLUMN_META_DATA];

        $replayProgress = $this->normalizeReplayProgress($local, $entity, $opts);
        $progressChange = $this->shouldProgressUpdate($local, $entity, $opts);

        if (true === $progressChange || true === (clone $local)->apply($entity, fields: $keys)->isChanged($keys)) {
            try {
                $local = $local->apply(
                    entity: $entity,
                    fields: array_merge($keys, [iState::COLUMN_EXTRA]),
                );

                $changes = $local->diff(fields: $keys);

                if (true === $progressChange || count($changes) >= 1) {
                    $_keys = array_merge($keys, [iState::COLUMN_EXTRA]);
                    if (true === $progressChange) {
                        $_keys[] = iState::COLUMN_VIA;
                    }
                    if (true === $replayProgress) {
                        $_keys[] = iState::COLUMN_WATCHED;
                        $_keys[] = iState::COLUMN_UPDATED;
                    }

                    $_keys = array_values(array_unique($_keys));

                    $local = $local->apply($entity, fields: $_keys);
                    if (true === $replayProgress) {
                        $local = $local->setContext(Options::REPLAY_PROGRESS, true);
                    }

                    $changeLog = $changes;
                    if (true === $progressChange) {
                        $changeLog = $local->diff(fields: $_keys);
                    }

                    $message = "[T] Updated '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}' ";

                    $this->logger->log(
                        true === $progressChange ? LogLevel::NOTICE : LogLevel::INFO,
                        $message . (true === $progressChange ? 'due to play progress change.' : 'metadata.'),
                        [
                            'mapper' => after_last(self::class, '\\'),
                            'history' => [
                                'id' => $local->id ?? 'New',
                                'title' => $local->getName(),
                            ],
                            'changes' => $changeLog,
                            'identity' => [
                                'user' => $this->userContext->name ?? 'main',
                                'backend' => $entity->via,
                            ],
                        ],
                    );
                }

                if (false === $inDryRunMode) {
                    $this->db->update($local, $opts);
                    if (true === $progressChange) {
                        $itemId = r('{type}://{id}:{tainted}@{backend}', [
                            'type' => $entity->type,
                            'backend' => $entity->via,
                            'tainted' => 'untainted',
                            'id' => ag($entity->getMetadata($entity->via), iState::COLUMN_ID, '??'),
                        ]);
                        $this->progressItems[$itemId] = $local;
                        if (null !== ($onProgressUpdate = ag($opts, Options::STATE_PROGRESS_EVENT, null))) {
                            $onProgressUpdate($local);
                        }
                    }
                }

                if (null === ($this->changed[$local->id] ?? null)) {
                    $this->actions[$local->type]['updated']++;
                    Message::increment("{$entity->via}.{$local->type}.updated");
                }

                $this->changed[$local->id] = $this->objects[$local->id] = $local->id;
            } catch (PDOException $e) {
                if (true === $this->rethrowLock($e, $opts)) {
                    throw $e;
                }

                $this->actions[$local->type]['failed']++;
                Message::increment("{$entity->via}.{$local->type}.failed");
                $this->logger->error(
                    ...lw(
                        message: "[T] Failed to update metadata for '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'. {exception.message}",
                        context: [
                            'mapper' => after_last(self::class, '\\'),
                            'history' => [
                                'id' => $local->id ?? 'New',
                                'title' => $local->getName(),
                            ],
                            'state' => [
                                'database' => $local->getAll(),
                                'backend' => $entity->getAll(),
                            ],
                            'identity' => [
                                'user' => $this->userContext->name ?? 'main',
                                'backend' => $entity->via,
                            ],
                            ...exception_log($e),
                        ],
                        e: $e,
                    ),
                );
            }

            return $this;
        }

        $msg = "[T] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', no metadata changes detected.";
        $context = [
            'mapper' => after_last(self::class, '\\'),
            'history' => [
                'id' => $local->id ?? 'New',
                'title' => $local->getName(),
            ],
            'identity' => [
                'user' => $this->userContext->name ?? 'main',
                'backend' => $entity->via,
            ],
        ];

        if (true === $metadataOnly) {
            if (null !== $writer) {
                $writer(Level::Info, $msg, $context);
            }
            return $this;
        }

        if ($entity->isWatched() !== $local->isWatched()) {
            $reasons = [];

            if (true === $entity->isTainted()) {
                $reasons[] = 'metadata-only event';
            }

            if (count($reasons) < 1) {
                $reasons[] = 'Abnormal state detected.';
            }

            $this->logger->notice(
                "[T] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', reported '{state}' vs local '{local_state}', state change ignored due to '{reasons}'.",
                [
                    'mapper' => after_last(self::class, '\\'),
                    'operation' => 'mapper.transition',
                    'error' => 'state_change_ignored',
                    'history' => [
                        'id' => $local->id ?? 'New',
                        'title' => $entity->getName(),
                    ],
                    'state' => $entity->isWatched() ? 'played' : 'unplayed',
                    'local_state' => $local->isWatched() ? 'played' : 'unplayed',
                    'reasons' => implode(', ', $reasons),
                    'identity' => [
                        'user' => $this->userContext->name ?? 'main',
                        'backend' => $entity->via,
                    ],
                ],
            );

            return $this;
        }

        if (true === $this->inTraceMode()) {
            $this->logger->info($msg, $context);
        } elseif (null !== $writer) {
            $writer(Level::Info, $msg, $context);
        }

        return $this;
    }

    /**
     * Handle old entities.
     *
     * @param iState $local The local entity.
     * @param iState $entity The entity to handle.
     * @param array $opts Additional options.
     *
     * @return self
     */
    private function handleOldEntity(iState $local, iState $entity, array $opts = []): self
    {
        $keys = [iState::COLUMN_META_DATA];
        $inDryRunMode = $this->inDryRunMode();
        $writer = ag($opts, Options::LOG_TO_WRITER, null);

        $cloned = clone $local;

        // -- Handle mark as unplayed logic.
        if (false === $entity->isWatched() && true === $cloned->shouldMarkAsUnplayed($entity, $this->userContext)) {
            try {
                $local = $local
                    ->apply(
                        entity: $entity,
                        fields: array_merge($keys, [iState::COLUMN_EXTRA]),
                    )
                    ->markAsUnplayed($entity);

                if (null !== ($testFunc = ag($opts, 'test_mark_as_unplayed', null))) {
                    $testFunc(true, $local);
                }

                if (false === $inDryRunMode) {
                    $this->db->update($local, $opts);
                    if (null !== ($onStateUpdate = ag($opts, Options::STATE_UPDATE_EVENT, null))) {
                        $onStateUpdate($local);
                    }
                }

                $this->logger->notice("[O] Marked '#{history.id}: {history.title}' as 'unplayed' by '{identity.user}@{identity.backend}'.", [
                    'mapper' => after_last(self::class, '\\'),
                    'history' => [
                        'id' => $cloned->id ?? 'New',
                        'title' => $cloned->getName(),
                    ],
                    'changes' => $local->diff(),
                    'identity' => [
                        'backend' => $entity->via,
                        'user' => $this->userContext->name ?? 'main',
                    ],
                ]);

                if (null === ($this->changed[$local->id] ?? null)) {
                    $this->actions[$local->type]['updated']++;
                    Message::increment("{$entity->via}.{$local->type}.updated");
                }

                $this->changed[$local->id] = $this->objects[$local->id] = $local->id;
            } catch (PDOException $e) {
                if (true === $this->rethrowLock($e, $opts)) {
                    throw $e;
                }

                $this->actions[$local->type]['failed']++;
                Message::increment("{$entity->via}.{$local->type}.failed");
                $this->logger->error(
                    ...lw(
                        message: "[O] Failed to mark '#{history.id}: {history.title}' as unplayed by '{identity.user}@{identity.backend}'. {exception.message}",
                        context: [
                            'mapper' => after_last(self::class, '\\'),
                            'history' => [
                                'id' => $cloned->id ?? 'New',
                                'title' => $cloned->getName(),
                            ],
                            'state' => [
                                'database' => $cloned->getAll(),
                                'backend' => $entity->getAll(),
                            ],
                            'identity' => [
                                'user' => $this->userContext->name ?? 'main',
                                'backend' => $entity->via,
                            ],
                            ...exception_log($e),
                        ],
                        e: $e,
                    ),
                );
            }

            return $this;
        }

        $replayProgress = $this->normalizeReplayProgress($local, $entity, $opts);
        $progressChange = $this->shouldProgressUpdate($local, $entity, $opts);

        $updateMeta = true === (bool) ag($this->options, Options::MAPPER_ALWAYS_UPDATE_META);
        $hasMeta = count($cloned->getMetadata($entity->via)) >= 1;

        // -- this sometimes leads to never ending updates as data from backends conflicts.
        if (false === $hasMeta || true === $progressChange || true === $updateMeta) {
            if (false === $hasMeta || $progressChange || (clone $cloned)->apply($entity, $keys)->isChanged($keys)) {
                try {
                    $local = $local->apply(
                        entity: $entity,
                        fields: array_merge($keys, [iState::COLUMN_EXTRA]),
                    );

                    $changes = $local->diff(fields: $keys);

                    if (true === $progressChange || false === $hasMeta || count($changes) >= 1) {
                        $_keys = array_merge($keys, [iState::COLUMN_EXTRA]);
                        if (true === $progressChange) {
                            $_keys[] = iState::COLUMN_VIA;
                        }

                        if (true === $replayProgress) {
                            $_keys[] = iState::COLUMN_WATCHED;
                            $_keys[] = iState::COLUMN_UPDATED;
                        }

                        $_keys = array_values(array_unique($_keys));
                        $local = $local->apply($entity, fields: $_keys);
                        if (true === $replayProgress) {
                            $local = $local->setContext(Options::REPLAY_PROGRESS, true);
                        }

                        $changeLog = $changes;
                        if (true === $progressChange) {
                            $changeLog = $local->diff(fields: $_keys);
                        }

                        $message = "[O] Updated '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'";
                        $this->logger->log(
                            true === $progressChange ? LogLevel::NOTICE : LogLevel::INFO,
                            $message . (true === $progressChange ? ' due to play progress change.' : ' metadata.'),
                            [
                                'mapper' => after_last(self::class, '\\'),
                                'history' => [
                                    'id' => $cloned->id ?? 'New',
                                    'title' => $cloned->getName(),
                                ],
                                'changes' => $changeLog,
                                'identity' => [
                                    'user' => $this->userContext->name ?? 'main',
                                    'backend' => $entity->via,
                                ],
                            ],
                        );
                    }

                    if (false === $inDryRunMode) {
                        $this->db->update($local, $opts);
                        if (true === $progressChange) {
                            $itemId = r('{type}://{id}:{tainted}@{backend}', [
                                'type' => $entity->type,
                                'backend' => $entity->via,
                                'tainted' => 'untainted',
                                'id' => ag($entity->getMetadata($entity->via), iState::COLUMN_ID, '??'),
                            ]);
                            $this->progressItems[$itemId] = $local;
                            if (null !== ($onProgressUpdate = ag($opts, Options::STATE_PROGRESS_EVENT, null))) {
                                $onProgressUpdate($local);
                            }
                        }
                    }

                    if (null === ($this->changed[$local->id] ?? null)) {
                        $this->actions[$local->type]['updated']++;
                        Message::increment("{$entity->via}.{$local->type}.updated");
                    }

                    $this->changed[$local->id] = $this->objects[$local->id] = $local->id;
                } catch (PDOException $e) {
                    if (true === $this->rethrowLock($e, $opts)) {
                        throw $e;
                    }

                    $this->actions[$local->type]['failed']++;
                    Message::increment("{$entity->via}.{$local->type}.failed");
                    $this->logger->error(
                        ...lw(
                            message: "[O] Failed to update '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'. {exception.message}",
                            context: [
                                'mapper' => after_last(self::class, '\\'),
                                'history' => [
                                    'id' => $cloned->id ?? 'New',
                                    'title' => $cloned->getName(),
                                ],
                                'state' => [
                                    'database' => $cloned->getAll(),
                                    'backend' => $entity->getAll(),
                                ],
                                'identity' => [
                                    'user' => $this->userContext->name ?? 'main',
                                    'backend' => $entity->via,
                                ],
                                ...exception_log($e),
                            ],
                            e: $e,
                        ),
                    );
                }

                return $this;
            }
        }

        Message::increment("{$entity->via}.{$entity->type}.ignored_not_played_since_last_sync");

        $hasAfter = null !== ($opts[Options::AFTER] ?? null) && true === $opts[Options::AFTER] instanceof iDate;
        if ($entity->isWatched() !== $local->isWatched() && $hasAfter) {
            // The backend sets this marker only when its played-date workaround is enabled.
            if ($entity->isWatched() && true === $entity->getContext('should_mark', false)) {
                $this->logger->notice(
                    "[O] '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}' date '{comparison.remote_date}' is older than last sync date '{comparison.local_date}'. Played-date workaround applied to mark as played.",
                    [
                        'mapper' => after_last(self::class, '\\'),
                        'operation' => 'mapper.old_entity',
                        'error' => 'stale_played_date',
                        'history' => [
                            'id' => $cloned->id ?? 'New',
                            'title' => $entity->getName(),
                        ],
                        'comparison' => [
                            'remote_date' => make_date($entity->updated),
                            'local_date' => make_date($opts[Options::AFTER]),
                            'delta_seconds' => $opts[Options::AFTER]->getTimestamp() - $entity->updated,
                        ],
                        'identity' => [
                            'user' => $this->userContext->name ?? 'main',
                            'backend' => $entity->via,
                        ],
                    ],
                );
                $entity->updated = $opts[Options::AFTER]->getTimestamp() + 1;
                $entity = $entity->setMeta(iState::COLUMN_META_DATA_PLAYED_AT, $entity->updated);
                $entity->removeContext('should_mark');
                $entity->updateOriginal();
                return $this->add($entity, $opts);
            }

            $this->logger->notice(
                "[O] '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}' date '{comparison.remote_date}' is older than last sync date '{comparison.local_date}'. Queueing for re-processing. Check FAQ.",
                [
                    'mapper' => after_last(self::class, '\\'),
                    'operation' => 'mapper.old_entity',
                    'error' => 'dm001_stale_date',
                    'history' => [
                        'id' => $cloned->id ?? 'New',
                        'title' => $entity->getName(),
                    ],
                    'comparison' => [
                        'remote_date' => make_date($entity->updated),
                        'local_date' => make_date($opts[Options::AFTER]),
                        'delta_seconds' => $opts[Options::AFTER]->getTimestamp() - $entity->updated,
                    ],
                    'state' => $entity->isWatched() ? 'played' : 'unplayed',
                    'local_state' => $local->isWatched() ? 'played' : 'unplayed',
                    'identity' => [
                        'user' => $this->userContext->name ?? 'main',
                        'backend' => $entity->via,
                    ],
                ],
            );

            $entity->metadata = ag_set(
                $entity->getMetadata(),
                "{$entity->via}." . iState::COLUMN_META_DATA_PLAYED_AT,
                $entity->updated,
            );
            $entity->setIsTainted(true);
            $opts[Options::SKIP_STATE] = true;
            if (null !== ($callback = ag($opts, Options::ON_SKIP_STATE))) {
                $callback($entity);
            }
            return $this->add($entity, $opts);
        }

        $msg = "[O] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', no changes detected.";
        $context = [
            'mapper' => after_last(self::class, '\\'),
            'history' => [
                'id' => $cloned->id ?? 'New',
                'title' => $cloned->getName(),
            ],
            'identity' => [
                'user' => $this->userContext->name ?? 'main',
                'backend' => $entity->via,
            ],
        ];

        if (true === $this->inTraceMode()) {
            $this->logger->info($msg, $context);
        } elseif (null !== $writer) {
            $writer(Level::Info, $msg, $context);
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function add(iState $entity, array $opts = []): self
    {
        // -- Set FORCE_FULL context on entity if flag is present in opts
        if (true === (bool) ag($opts, Options::FORCE_FULL, false)) {
            $entity = $entity->setContext(Options::FORCE_FULL, true);
        }

        if (!$entity->hasGuids() && !$entity->hasRelativeGuid()) {
            $this->logger->warning(
                "[A] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', no external guids.",
                [
                    'mapper' => after_last(self::class, '\\'),
                    'operation' => 'mapper.add',
                    'error' => 'no_external_guids',
                    'history' => [
                        'id' => $entity->id ?? 'New',
                        'title' => $entity->getName(),
                    ],
                    'identity' => [
                        'backend' => $entity->via,
                        'user' => $this->userContext->name ?? 'main',
                    ],
                ],
            );
            Message::increment("{$entity->via}.{$entity->type}.failed_no_guid");
            return $this;
        }

        if (true === $entity->isEpisode() && $entity->episode < 1) {
            $this->logger->notice(
                "[A] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', marked as episode but no episode number.",
                [
                    'mapper' => after_last(self::class, '\\'),
                    'operation' => 'mapper.add',
                    'error' => 'no_episode_number',
                    'history' => [
                        'id' => $entity->id ?? ag($entity->getMetadata($entity->via), iState::COLUMN_ID, '??'),
                        'title' => $entity->getName(),
                    ],
                    'data' => $entity->getAll(),
                    'identity' => [
                        'user' => $this->userContext->name ?? 'main',
                        'backend' => $entity->via,
                    ],
                ],
            );
            Message::increment("{$entity->via}.{$entity->type}.failed_no_episode_number");
            return $this;
        }

        /**
         * Handle adding new item logic.
         */
        if (null === ($local = $this->get($entity))) {
            return $this->addNewItem($entity, $opts);
        }

        /**
         * ONLY update backend metadata
         * if metadataOnly is set or the event is tainted.
         */
        if (true === (bool) ag($opts, Options::IMPORT_METADATA_ONLY) || true === $entity->isTainted()) {
            return $this->handleTainted($local, $entity, $opts);
        }

        // -- Item date is older than recorded last sync date logic handling.
        $hasAfter = null !== ($opts[Options::AFTER] ?? null) && true === $opts[Options::AFTER] instanceof iDate;
        if (true === $hasAfter && $opts[Options::AFTER]->getTimestamp() >= $entity->updated) {
            return $this->handleOldEntity($local, $entity, $opts);
        }

        /**
         * Fix for issue #329 {@see https://github.com/arabcoders/watchstate/issues/329}
         *
         * This conditional block should proceed only if specific conditions are met.
         * 1- the backend state is [unwatched] while the db state is [watched]
         * 2- if the db.metadata.backend.played_at is equal to entity.updated or the db.metadata has no data.
         * 3 - mark entity as tainted and re-process it.
         */
        if (true === $hasAfter && true === $local->isWatched() && false === $entity->isWatched()) {
            $message = "[A] Conflict detected for '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', backend '{new_state}' vs local '{current_state}'.";
            $hasMeta = count($local->getMetadata($entity->via)) >= 1;
            $hasDate = $entity->updated === ag($local->getMetadata($entity->via), iState::COLUMN_META_DATA_PLAYED_AT);

            if (false === $hasMeta) {
                $message .= ' No metadata. Queueing item for re-processing.';
            }

            if (true === $hasMeta && true === $hasDate) {
                $message .= ' db.metadata.played_at matches entity.updated. Queueing item for re-processing.';
            }

            $this->logger->warning($message, [
                'mapper' => after_last(self::class, '\\'),
                'history' => [
                    'id' => $local->id ?? 'New',
                    'title' => $entity->getName(),
                ],
                'current_state' => $local->isWatched() ? 'played' : 'unplayed',
                'new_state' => $entity->isWatched() ? 'played' : 'unplayed',
                'identity' => [
                    'user' => $this->userContext->name ?? 'main',
                    'backend' => $entity->via,
                ],
            ]);

            if (false === $hasMeta || true === $hasDate) {
                $metadata = $entity->getMetadata();
                $metadata[$entity->via][iState::COLUMN_META_DATA_PLAYED_AT] = $entity->updated;
                $entity->metadata = $metadata;
                $entity->setIsTainted(true);
                return $this->add($entity, $opts);
            }
        }

        return $this->handleUntaintedEntity($local, $entity, $opts);
    }

    /**
     * Handle Untainted entities.
     */
    public function handleUntaintedEntity(iState $local, iState $entity, array $opts = []): self
    {
        $inDryRunMode = $this->inDryRunMode();
        $writer = ag($opts, Options::LOG_TO_WRITER, null);

        $cloned = clone $local;

        $replayProgress = $this->normalizeReplayProgress($local, $entity, $opts);
        $progressChange = $this->shouldProgressUpdate($local, $entity, $opts);
        $keys = $opts['diff_keys'] ?? $this->getDefaultDiffKeys();

        $shouldMark = $cloned->shouldMarkAsUnplayed($entity, $this->userContext);
        $_keys = array_merge($keys, [iState::COLUMN_EXTRA]);
        if (true === $progressChange) {
            $_keys[] = iState::COLUMN_VIA;
        }

        if (true === $replayProgress) {
            $_keys[] = iState::COLUMN_WATCHED;
            $_keys[] = iState::COLUMN_UPDATED;
        }

        $_keys = array_values(array_unique($_keys));

        $local = $local->apply(entity: $entity, fields: $_keys);
        if (true === $replayProgress) {
            $local = $local->setContext(Options::REPLAY_PROGRESS, true);
        }
        $changedKeys = $local->diff(fields: $keys);

        if (false === $progressChange && false === $shouldMark && count($changedKeys) < 1) {
            $msg = "[U] Ignoring '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', no changes detected.";

            $context = [
                'mapper' => after_last(self::class, '\\'),
                'history' => [
                    'id' => $cloned->id ?? 'New',
                    'title' => $cloned->getName(),
                ],
                'identity' => [
                    'backend' => $entity->via,
                    'user' => $this->userContext->name ?? 'main',
                ],
            ];

            if (true === $this->inTraceMode()) {
                $context['state'] = [
                    'database' => $cloned->getAll(),
                    'backend' => $entity->getAll(),
                ];
            }

            if ($this->inTraceMode()) {
                $this->logger->info($msg, $context);
            } elseif (null !== $writer) {
                $writer(Level::Info, $msg, $context);
            }

            Message::increment("{$entity->via}.{$entity->type}.ignored_no_change");

            return $this;
        }

        try {
            /**
             * Fix for issue #770 {@see https://github.com/arabcoders/watchstate/issues/770}
             * Ensure mark as unplayed logic works correctly.
             */
            if (true === $shouldMark) {
                $local = $local->markAsUnplayed($cloned);
                if (null !== ($testFunc = ag($opts, 'test_mark_as_unplayed', null))) {
                    $testFunc(true, $local);
                }
            }

            $changes = $local->diff(fields: $_keys);
            $pointerChanges = $local->diff(fields: array_keys($this->pointerChangeKeys));
            if (true === $this->hasPointerChanges($pointerChanges)) {
                $this->removePointers($cloned)->addPointers($local, $local->id);
            }

            $message = "[U] Updated '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'.";

            $stateChange = $cloned->isWatched() !== $local->isWatched();

            if (true === $progressChange) {
                $message .= ' Due to play progress change.';
            }

            if (true === $stateChange) {
                $message = "[U] Updated '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}', marked as '{state}'.";
            }

            if (true === $progressChange || count($changes) >= 1) {
                $this->logger->log($progressChange || $stateChange ? LogLevel::NOTICE : LogLevel::INFO, $message, [
                    'mapper' => after_last(self::class, '\\'),
                    'history' => [
                        'id' => $cloned->id ?? 'New',
                        'title' => $cloned->getName(),
                    ],
                    'state' => $local->isWatched() ? 'played' : 'unplayed',
                    'changes' => $changes,
                    'identity' => [
                        'user' => $this->userContext->name ?? 'main',
                        'backend' => $entity->via,
                    ],
                ]);
            }

            if (false === $inDryRunMode) {
                $this->db->update($local, $opts);
                $onStateUpdate = ag($opts, Options::STATE_UPDATE_EVENT);
                if (null !== $onStateUpdate && false === $replayProgress && false === $this->isRewatchSave($cloned, $entity, $opts)) {
                    $onStateUpdate($local);
                }
                if (true === $progressChange && (false === $stateChange || true === $replayProgress)) {
                    $itemId = r('{type}://{id}:{tainted}@{backend}', [
                        'type' => $entity->type,
                        'backend' => $entity->via,
                        'tainted' => 'untainted',
                        'id' => ag($entity->getMetadata($entity->via), iState::COLUMN_ID, '??'),
                    ]);
                    $this->progressItems[$itemId] = $local;
                    if (null !== ($onProgressUpdate = ag($opts, Options::STATE_PROGRESS_EVENT, null))) {
                        $onProgressUpdate($local);
                    }
                }
            }

            if (null === ($this->changed[$local->id] ?? null)) {
                $this->actions[$local->type]['updated']++;
                Message::increment("{$entity->via}.{$entity->type}.updated");
            }

            $this->changed[$local->id] = $this->objects[$local->id] = $local->id;
        } catch (PDOException $e) {
            if (true === $this->rethrowLock($e, $opts)) {
                throw $e;
            }

            $this->actions[$local->type]['failed']++;
            Message::increment("{$entity->via}.{$local->type}.failed");
            $this->logger->error(
                ...lw(
                    message: "[U] Failed to update '#{history.id}: {history.title}' by '{identity.user}@{identity.backend}'. {exception.message}",
                    context: [
                        'mapper' => after_last(self::class, '\\'),
                        'history' => [
                            'id' => $cloned->id ?? 'New',
                            'title' => $cloned->getName(),
                        ],
                        'state' => [
                            'database' => $cloned->getAll(),
                            'backend' => $entity->getAll(),
                        ],
                        'identity' => [
                            'user' => $this->userContext->name ?? 'main',
                            'backend' => $entity->via,
                        ],
                        ...exception_log($e),
                    ],
                    e: $e,
                ),
            );
        }

        return $this;

        return $this;
    }

    /**
     * Check unchanged reports before taking the writer. Re-read any rows that will be reconciled.
     *
     * @param list<array{entity:iState,opts:array}> $batch
     * @param Closure(Closure): mixed $write
     */
    public function addBatch(array $batch, Closure $write): void
    {
        $matches = [];
        foreach ($batch as $index => $item) {
            $id = $this->getPointer($item['entity'], indexedOnly: true);
            if (true === is_int($id)) {
                $matches[$index] = $id;
            }
        }

        if (false === $this->inTraceMode() && false === $this->inDryRunMode()) {
            $rows = $this->db->getRowsById(array_values(array_unique($matches)));
            $unchanged = [];
            foreach ($batch as $index => $item) {
                $entity = $item['entity'];
                $row = $rows[$matches[$index] ?? 0] ?? null;
                if (
                    null === $row
                    || null === ($counter = $this->batchReportSkipCounter($entity::fromArray($row), $entity, $item['opts']))
                ) {
                    // Earlier writes can change the match or decision for every report after this one.
                    break;
                }

                unset($batch[$index], $matches[$index]);
                $key = "{$entity->via}.{$entity->type}.{$counter}";
                $unchanged[$key] = ($unchanged[$key] ?? 0) + 1;
            }
            foreach ($unchanged as $key => $count) {
                Message::increment($key, $count);
            }
        }

        if ([] === $batch) {
            return;
        }

        $write(function () use ($batch, $matches): void {
            $this->batchRows = $this->db->getRowsById(array_values(array_unique($matches)));
            try {
                foreach ($batch as $item) {
                    $this->add($item['entity'], $item['opts']);
                }

                if ([] !== $this->progressItems && false === $this->inDryRunMode()) {
                    $this->queueProgress([
                        EventsRepository::class => new EventsRepository($this->db->getDBLayer()),
                        Options::FAIL_FAST_ON_LOCK => true,
                        'cached' => true,
                    ]);
                }
            } finally {
                $this->batchRows = [];
            }
        });
    }

    /**
     * Move committed progress from the user's journal to the dispatcher's journal.
     */
    public function publishImportProgress(): void
    {
        if (null === $this->userContext || 'main' === $this->userContext->name || true === $this->inDryRunMode()) {
            return;
        }

        $local = new EventsRepository($this->db->getDBLayer())
            ->setSort(EventsTable::COLUMN_CREATED_AT)
            ->setAscendingOrder()
            ->setPerpage(128);
        $criteria = [
            EventsTable::COLUMN_EVENT => ProcessProgressEvent::NAME,
            EventsTable::COLUMN_STATUS => EventStatus::PENDING->value,
        ];
        $opts = [Options::FAIL_FAST_ON_LOCK => true];

        while ([] !== ($events = $local->findAll($criteria, opts: $opts))) {
            $journal = Container::get(EventsRepository::class);
            $journal->publishImportProgress($events);

            $local->remove([
                EventsTable::COLUMN_ID => [DBLayer::IS_IN, array_column($events, 'id')],
            ], $opts);
        }
    }

    private function batchReportSkipCounter(iState $local, iState $report, array $opts): ?string
    {
        if (
            $local->watched !== $report->watched
            || $local->type !== $report->type
            || $local->season !== $report->season
            || $local->episode !== $report->episode
            || isset($opts[Options::LOG_TO_WRITER])
            || isset($opts['diff_keys'])
        ) {
            return null;
        }

        $known = $local->getMetadata($report->via);
        $after = $opts[Options::AFTER] ?? null;
        if (
            true === $after instanceof iDate
            && $after->getTimestamp() >= $report->updated
            && false === (bool) ag($opts, Options::IMPORT_METADATA_ONLY)
            && false === $report->isTainted()
        ) {
            if (
                [] === $known
                || false === $report->hasGuids() && false === $report->hasRelativeGuid()
                || true === $report->isEpisode() && $report->episode < 1
                || false === $report->isWatched() && true === $local->shouldMarkAsUnplayed($report, $this->userContext)
                // A replay qualifies as a progress update before normalization.
                || true === $this->shouldProgressUpdate($local, $report, $opts)
            ) {
                return null;
            }

            if (true === (bool) ag($this->options, Options::MAPPER_ALWAYS_UPDATE_META)) {
                $keys = [iState::COLUMN_META_DATA];
                if (true === (clone $local)->apply($report, $keys)->isChanged($keys)) {
                    return null;
                }
            }

            return 'ignored_not_played_since_last_sync';
        }

        $reported = $report->getMetadata($report->via);
        if (
            [] === $reported
            || $known !== array_replace_recursive($known, $reported)
            || $local->guids !== array_replace_recursive($local->guids, $report->guids)
            || $local->parent !== array_replace_recursive($local->parent, $report->parent)
            || true === $local->shouldMarkAsUnplayed($report, $this->userContext)
        ) {
            return null;
        }

        return 'ignored_no_change';
    }

    /**
     * @inheritdoc
     */
    public function get(iState $entity): ?iState
    {
        if (false === ($pointer = $this->getPointer($entity))) {
            return null;
        }

        if (true === $pointer instanceof iState) {
            return $pointer;
        }

        $entity->id = $pointer;

        if (isset($this->batchRows[$pointer])) {
            $row = $this->batchRows[$pointer];
            // A second report for this row must see changes from the first report.
            unset($this->batchRows[$pointer]);
            return $entity::fromArray($row);
        }

        return $this->db->get($entity);
    }

    /**
     * @inheritdoc
     */
    public function remove(iState $entity): bool
    {
        $this->removePointers($entity);

        if (null !== $entity->id) {
            unset($this->objects[$entity->id], $this->changed[$entity->id]);
        }

        return $this->db->remove($entity);
    }

    /**
     * @inheritdoc
     */
    public function commit(): array
    {
        try {
            $this->queueProgress();
        } catch (CacheInvalidArgumentException $e) {
            $this->logger->error(
                ...lw(
                    message: 'Failed to queue progress events. {exception.message}',
                    context: [
                        'mapper' => after_last(self::class, '\\'),
                        ...exception_log($e),
                    ],
                    e: $e,
                ),
            );
        }

        $list = $this->actions;

        $this->reset();

        return $list;
    }

    private function queueProgress(array $opts = []): void
    {
        if (true === $this->inDryRunMode() || [] === $this->progressItems) {
            return;
        }

        $name = '{type}://{id}@{backend}';
        $opts['unique'] = true;
        if (null !== $this->userContext) {
            $opts[Options::CONTEXT_USER] = $this->userContext->name;
            $name .= '/' . $this->userContext->name;
        }

        foreach ($this->progressItems as $entity) {
            $eventOpts = $opts;
            $eventOpts[EventsTable::COLUMN_REFERENCE] = r($name, [
                'type' => $entity->type,
                'backend' => $entity->via,
                'id' => ag($entity->getMetadata($entity->via), iState::COLUMN_ID, '??'),
            ]);

            if (true === (bool) $entity->getContext(Options::REPLAY_PROGRESS, false)) {
                $eventOpts[Options::REPLAY_PROGRESS] = true;
            }

            queue_event(ProcessProgressEvent::NAME, [iState::COLUMN_ID => $entity->id], $eventOpts);
        }

        $this->progressItems = [];
    }

    /**
     * @inheritdoc
     */
    public function has(iState $entity): bool
    {
        return null !== $this->get($entity);
    }

    /**
     * @inheritdoc
     */
    public function reset(): self
    {
        $this->actions = [
            iState::TYPE_MOVIE => ['added' => 0, 'updated' => 0, 'failed' => 0],
            iState::TYPE_EPISODE => ['added' => 0, 'updated' => 0, 'failed' => 0],
        ];

        $this->changed = $this->objects = $this->pointers = $this->progressItems = [];

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getObjects(array $opts = []): array
    {
        $list = [];

        $entity = $this->options['class'] ?? Container::get(iState::class);

        foreach ($this->objects as $id) {
            $list[] = $entity::fromArray([iState::COLUMN_ID => $id]);
        }

        if (empty($list)) {
            return [];
        }

        return $this->db->find(...$list);
    }

    /**
     * @inheritdoc
     */
    public function getObjectsCount(): int
    {
        return count($this->objects);
    }

    /**
     * @inheritdoc
     */
    public function count(): int
    {
        return count($this->changed);
    }

    /**
     * @inheritdoc
     */
    public function setLogger(iLogger $logger): self
    {
        $this->logger = $logger;
        $this->db->setLogger($logger);
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getLogger(): iLogger
    {
        return $this->logger;
    }

    /**
     * @inheritdoc
     */
    public function setDatabase(iDB $db): self
    {
        $this->db = $db;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function inDryRunMode(): bool
    {
        return true === (bool) ag($this->options, Options::DRY_RUN, false);
    }

    /**
     * @inheritdoc
     */
    public function inTraceMode(): bool
    {
        return true === (bool) ag($this->options, Options::DEBUG_TRACE, false);
    }

    /**
     * @inheritdoc
     */
    public function getPointersList(): array
    {
        return $this->pointers;
    }

    /**
     * @inheritdoc
     */
    public function getChangedList(): array
    {
        return $this->changed;
    }

    /**
     * @inheritdoc
     */
    public function computeChanges(array $backends): array
    {
        return [];
    }

    /**
     * Adds pointers to the entity.
     *
     * @param iState $entity The entity to extract the pointers from.
     * @param string|int $pointer The pointer to database object id.
     * @param bool $fast skip validation.
     *
     * @return static The updated import instance.
     */
    protected function addPointers(iState $entity, string|int $pointer, bool $fast = false): static
    {
        if (false === $fast) {
            foreach ($entity->getRelativePointers() as $key) {
                $this->pointers[$key] = $pointer;
            }

            foreach ($entity->getPointers() as $key) {
                $this->pointers[$key . '/' . $entity->type] = $pointer;
            }

            return $this;
        }

        foreach ($entity->getRelativeGuids() as $key => $val) {
            if (null === $val || '' === (string) $val) {
                continue;
            }

            if (!is_string($val) && !is_int($val)) {
                continue;
            }

            $this->pointers['r' . $key . '://' . $val] = $pointer;
        }

        $guids = array_intersect_key($entity->getGuids(), Guid::getSupported());
        foreach ($guids as $key => $val) {
            if (null === $val || '' === (string) $val) {
                continue;
            }

            if (!is_string($val) && !is_int($val)) {
                continue;
            }

            $this->pointers[$key . '://' . $val . '/' . $entity->type] = $pointer;
        }

        return $this;
    }

    /**
     * Get pointer for database entity if exists.
     *
     * @param iState $entity The entity to get the pointer for.
     *
     * @return iState|int|string|bool int|string pointer for the object, or false if not registered.
     */
    protected function getPointer(iState $entity, bool $indexedOnly = false): iState|int|string|bool
    {
        if (null !== $entity->id && null !== ($this->objects[$entity->id] ?? null)) {
            if (false === $indexedOnly && true === $this->inTraceMode()) {
                $this->logger->debug("Matched via Direct id for '{type}:{name}'.", [
                    'name' => $entity->getName(),
                    'type' => $entity->type,
                ]);
            }
            return $entity->id;
        }

        foreach ($entity->getRelativePointers() as $key) {
            if (null === ($this->pointers[$key] ?? null)) {
                continue;
            }

            if (false === $indexedOnly && true === $this->inTraceMode()) {
                $this->logger->debug("Matched via rGUID '{type}:{name}'.", [
                    'name' => $entity->getName(),
                    'type' => $entity->type,
                ]);
            }
            return $this->pointers[$key];
        }

        foreach ($entity->getPointers() as $key) {
            $lookup = $key . '/' . $entity->type;
            if (null !== ($this->pointers[$lookup] ?? null)) {
                if (false === $indexedOnly && true === $this->inTraceMode()) {
                    $this->logger->debug("Matched via GUID '{type}: {name}'.", [
                        'name' => $entity->getName(),
                        'type' => $entity->type,
                    ]);
                }
                return $this->pointers[$lookup];
            }
        }

        if (false === $indexedOnly && null !== ($lazyEntity = $this->db->get($entity))) {
            $this->objects[$lazyEntity->id] = $lazyEntity->id;

            $this->addPointers($lazyEntity, $lazyEntity->id, true);

            return $lazyEntity;
        }

        return false;
    }

    /**
     * Removes entity pointers from mapper.
     *
     * @param iState $entity The entity contains the pointers to remove.
     *
     * @return static The updated instance of the class.
     */
    protected function removePointers(iState $entity): static
    {
        foreach ($entity->getPointers() as $key) {
            $lookup = $key . '/' . $entity->type;
            if (null !== ($this->pointers[$lookup] ?? null)) {
                unset($this->pointers[$lookup]);
            }
        }

        foreach ($entity->getRelativePointers() as $key) {
            if (null === ($this->pointers[$key] ?? null)) {
                continue;
            }

            unset($this->pointers[$key]);
        }

        return $this;
    }

    /**
     * Check if the progress update should be applied.
     * @param iState $old The old entity.
     * @param iState $new The new entity.
     * @param array $opts Additional options.
     *
     * @return bool True if the progress update should be applied, false otherwise.
     */
    private function shouldProgressUpdate(iState $old, iState $new, array $opts = []): bool
    {
        if (true === (bool) ag($opts, Options::IMPORT_METADATA_ONLY, false)) {
            return false;
        }

        if (true === (bool) ag($opts, Options::SKIP_STATE, false)) {
            return false;
        }

        $newPlayProgress = (int) ag($new->getMetadata($new->via), iState::COLUMN_META_DATA_PROGRESS);
        if ($newPlayProgress <= $this->getProgressMinimum()) {
            return false;
        }

        $oldPlayProgress = (int) ag($old->getMetadata($new->via), iState::COLUMN_META_DATA_PROGRESS);
        $playChanged = $newPlayProgress > ($oldPlayProgress + 10);

        [$allowUpdate, $minThreshold] = $this->getProgressThresholds();

        if (true === $new->isWatched() && $allowUpdate < $minThreshold) {
            if (true === $this->inTraceMode()) {
                $this->logger->info('Play progress update not allowed. Threshold is too low.');
            }
            return false;
        }

        return $playChanged;
    }

    private function isRewatchSave(iState $old, iState $new, array $opts): bool
    {
        if (false === $old->isWatched() || false === $new->isWatched()) {
            return false;
        }

        if (true !== ($opts[Options::PROGRESS_SAVE] ?? $new->getContext(Options::PROGRESS_SAVE, false))) {
            return false;
        }

        // A stop can repeat the last saved position without advancing it.
        [$threshold, $minimum] = $this->getProgressThresholds();
        return (
            $threshold >= $minimum
            && time() > ($old->updated + $threshold)
            && $this->getProgressMinimum() < (int) ag($new->getMetadata($new->via), iState::COLUMN_META_DATA_PROGRESS)
        );
    }

    /**
     * Normalize watched replay progress into an unplayed state with resume progress.
     */
    private function normalizeReplayProgress(iState $old, iState $new, array $opts = []): bool
    {
        if (true === (bool) ag($opts, Options::IMPORT_METADATA_ONLY, false)) {
            return false;
        }

        if (true === (bool) ag($opts, Options::SKIP_STATE, false)) {
            return false;
        }

        if (false === $old->isWatched() || false === $new->isWatched()) {
            return false;
        }

        if (false === (bool) ag($opts, Options::REPLAY_PROGRESS, $new->getContext(Options::REPLAY_PROGRESS, false))) {
            return false;
        }

        [$allowUpdate, $minThreshold] = $this->getProgressThresholds();
        if ($allowUpdate < $minThreshold) {
            return false;
        }

        $newPlayProgress = (int) ag($new->getMetadata($new->via), iState::COLUMN_META_DATA_PROGRESS, 0);
        $oldPlayProgress = (int) ag($old->getMetadata($new->via), iState::COLUMN_META_DATA_PROGRESS, 0);

        if ($newPlayProgress <= $this->getProgressMinimum() || $newPlayProgress <= ($oldPlayProgress + 10)) {
            return false;
        }

        $receivedAt = ag($new->getExtra($new->via), iState::COLUMN_EXTRA_DATE, null);
        $updated = null === $receivedAt ? time() : make_date($receivedAt)->getTimestamp();

        $new->watched = 0;
        $new->updated = max($old->updated + 1, $updated);
        $new->setMeta(iState::COLUMN_WATCHED, '0', $new->via);
        $new->setContext(Options::REPLAY_PROGRESS, true);

        return true;
    }

    /**
     * Get default diff keys list.
     */
    private function getDefaultDiffKeys(): array
    {
        if (null !== $this->defaultDiffKeys) {
            return $this->defaultDiffKeys;
        }

        $this->defaultDiffKeys = array_flip(
            array_keys_diff(
                base: array_flip(iState::ENTITY_KEYS),
                list: iState::ENTITY_IGNORE_DIFF_CHANGES,
                has: false,
            ),
        );

        return $this->defaultDiffKeys;
    }

    /**
     * Check if pointer-related fields changed.
     *
     * @param array $changes
     *
     * @return bool
     */
    private function hasPointerChanges(array $changes): bool
    {
        foreach ($this->pointerChangeKeys as $key => $_) {
            if (true !== array_key_exists($key, $changes)) {
                continue;
            }
            return true;
        }

        return false;
    }

    /**
     * Get cached progress thresholds.
     *
     * @return array{0:int,1:int}
     */
    private function getProgressThresholds(): array
    {
        if (null === $this->progressThreshold) {
            $this->progressThreshold = (int) Config::get('progress.threshold', 0);
        }

        if (null === $this->progressMinThreshold) {
            $this->progressMinThreshold = (int) Config::get('progress.minThreshold', 86_400);
        }

        return [$this->progressThreshold, $this->progressMinThreshold];
    }

    private function getProgressMinimum(): int
    {
        if (null === $this->progressMinimum) {
            $this->progressMinimum = (int) Config::get('progress.minimum', 60_000);
        }

        return $this->progressMinimum;
    }

    private function rethrowLock(Throwable $e, array $opts = []): bool
    {
        return true === (bool) ag($opts, Options::FAIL_FAST_ON_LOCK, false) && false !== stripos($e->getMessage(), 'database is locked');
    }
}
