<?php

declare(strict_types=1);

namespace App\Commands\State;

use App\Backends\Common\ClientInterface;
use App\Backends\Common\Request;
use App\Command;
use App\Libs\Attributes\DI\Inject;
use App\Libs\Attributes\Route\Cli;
use App\Libs\Config;
use App\Libs\Container;
use App\Libs\Database\DatabaseInterface;
use App\Libs\Entity\StateInterface as iState;
use App\Libs\Enums\Http\Status;
use App\Libs\Exceptions\RuntimeException;
use App\Libs\Extends\RetryableHttpClient;
use App\Libs\Extends\StreamLogHandler;
use App\Libs\LogSuppressor;
use App\Libs\Mappers\Import\DirectMapper;
use App\Libs\Mappers\ImportInterface as iImport;
use App\Libs\Message;
use App\Libs\Options;
use App\Libs\QueueRequests;
use App\Libs\Stream;
use App\Libs\UserContext;
use Closure;
use Generator;
use Monolog\Level;
use Monolog\Logger;
use PDO;
use Psr\Log\LoggerInterface as iLogger;
use Symfony\Component\Console\Input\InputInterface as iInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface as iOutput;
use Symfony\Contracts\HttpClient\HttpClientInterface as iHttp;
use Symfony\Contracts\HttpClient\ResponseInterface as iResponse;
use Throwable;

/**
 * Class ExportCommand
 *
 * Command for exporting play state to backends.
 *
 * @package App\Console\Commands\State
 */
#[Cli(command: self::ROUTE)]
class ExportCommand extends Command
{
    public const string ROUTE = 'state:export';

    public const string TASK_NAME = 'export';

    private const int PUSH_BATCH_SIZE = 512;

    /**
     * Class Constructor.
     *
     * @param DirectMapper $mapper The instance of the DirectMapper class.
     * @param QueueRequests $queue The instance of the QueueRequests class.
     * @param iLogger $logger The instance of the iLogger class.
     */
    public function __construct(
        #[Inject(DirectMapper::class)]
        private readonly iImport $mapper,
        private readonly QueueRequests $queue,
        private readonly iLogger $logger,
        private readonly LogSuppressor $suppressor,
        #[Inject(RetryableHttpClient::class)]
        private readonly iHttp $http,
    ) {
        set_time_limit(0);
        ini_set('memory_limit', '-1');

        parent::__construct();
    }

    /**
     * Configure the command.
     */
    protected function configure(): void
    {
        $this
            ->setName(self::ROUTE)
            ->setDescription('Export play state to backends.')
            ->addOption('force-full', 'f', InputOption::VALUE_NONE, 'Force full export. Ignore last export date.')
            ->addOption(
                'with-progress',
                null,
                InputOption::VALUE_NONE,
                'Export resume positions.',
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not commit changes to backends.')
            ->addOption(
                'sync-requests',
                null,
                InputOption::VALUE_NONE,
                'Send one request at a time instead of all at once. note: Slower but more reliable.',
            )
            ->addOption(
                'async-requests',
                null,
                InputOption::VALUE_NONE,
                'Send all requests at once. note: Faster but less reliable. Default.',
            )
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Set request timeout in seconds.')
            ->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Select user. Default is all users.')
            ->addOption(
                'select-backend',
                's',
                InputOption::VALUE_IS_ARRAY | InputOption::VALUE_OPTIONAL,
                'Select backend.',
            )
            ->addOption(
                'exclude',
                'e',
                InputOption::VALUE_NONE,
                'Inverse --select-backend logic. Exclude selected backends.',
            )
            ->addOption('ignore-date', 'i', InputOption::VALUE_NONE, 'Ignore date comparison.')
            ->addOption('logfile', null, InputOption::VALUE_REQUIRED, 'Save console output to file.');
    }

    /**
     * Make sure the command is not running in parallel.
     *
     * @param iInput $input The input object containing the command data.
     * @param iOutput $output The output object for displaying command output.
     *
     * @return int The exit code of the command execution.
     */
    protected function runCommand(iInput $input, iOutput $output): int
    {
        return $this->single(fn(): int => $this->process($input, $output), $output, [
            iLogger::class => $this->logger,
            Level::class => Level::Error,
        ]);
    }

    /**
     * Process the command by pulling and comparing status and then pushing.
     *
     * @param iInput $input
     * @param iOutput $output
     * @return int
     */
    protected function process(iInput $input, iOutput $output): int
    {
        if (null !== ($logfile = $input->getOption('logfile')) && true === $this->logger instanceof Logger) {
            $this->logger->setHandlers([
                $this->suppressor->withHandler(new StreamLogHandler(new Stream($logfile, 'w'), $output)),
            ]);
        }

        $mapperOpts = $dbOpts = [];

        if ($input->getOption('dry-run')) {
            $mapperOpts[Options::DRY_RUN] = true;
        }

        if ($input->getOption('trace')) {
            $mapperOpts[Options::DEBUG_TRACE] = true;
            $dbOpts[Options::DEBUG_TRACE] = true;
        }

        if (!empty($mapperOpts)) {
            $this->mapper->setOptions(options: $mapperOpts);
        }

        try {
            $users = array_map(
                fn(string $user): UserContext => get_user_context($user, $this->mapper, $this->logger),
                select_users($input->getOption('user')),
            );
        } catch (RuntimeException $e) {
            $this->logger->error(
                'Failed to resolve export users. {exception.message}',
                [
                    'operation' => 'export.resolve_users',
                    ...exception_log($e),
                ],
            );

            return self::FAILURE;
        }

        foreach ($users as $userContext) {
            if ([] === $dbOpts) {
                continue;
            }

            $userContext->db->setOptions($dbOpts);
        }

        if (false === ($syncRequests = $input->getOption('sync-requests'))) {
            $syncRequests = (bool) Config::get('http.default.sync_requests', false);
        }

        if (true === $input->getOption('async-requests')) {
            $syncRequests = false;
        }

        $selected = $input->getOption('select-backend');
        $isCustom = !empty($selected) && count($selected) > 0;
        $supported = Config::get('supported', []);
        $withProgress = true === $input->getOption('with-progress');
        $forceFull = true === $input->getOption('force-full');

        if (true === $input->getOption('dry-run')) {
            $this->logger->notice('Dry run mode. No changes will be committed.');
        }

        $this->logger->notice('Using WatchState {full_version}', [
            'full_version' => get_full_version(),
        ]);

        foreach ($users as $userContext) {
            $snapshot = null;
            try {
                $cursorUpdatedAt = $this->getCursor($userContext);
                $backends = $export = $push = [];
                $progressItems = [];
                $collectProgress = null;

                if (true === $withProgress) {
                    $collectProgress = static function (
                        iState $local,
                        string $target,
                        ?int $after,
                        ?iState $remote = null,
                    ) use (&$progressItems): void {
                        if (null !== $after && $local->updated_at <= $after) {
                            return;
                        }

                        $id = ag(($remote ?? $local)->getMetadata($target), iState::COLUMN_ID);
                        if (false === is_string($id) && false === is_int($id) || '' === $id || 0 >= $local->getPlayProgress()) {
                            return;
                        }

                        $metadata = $local->getMetadata();
                        if ($id !== ($metadata[$target][iState::COLUMN_ID] ?? null)) {
                            $metadata[$target][iState::COLUMN_ID] = $id;
                            $local = $local::fromArray(array_replace($local->getAll(), [iState::COLUMN_META_DATA => $metadata]));
                        }

                        $progressItems[$target][$id] = $local;
                    };
                }

                foreach ($userContext->config->getAll() as $backendName => $backend) {
                    $type = strtolower(ag($backend, 'type', 'unknown'));

                    if ($isCustom && $input->getOption('exclude') === $this->in_array($selected, $backendName)) {
                        $this->logger->info("Ignoring '{identity.user}@{identity.backend}'. As requested.", [
                            'identity' => [
                                'user' => $userContext->name,
                                'backend' => $backendName,
                            ],
                        ]);
                        continue;
                    }

                    if (true !== (bool) ag($backend, 'export.enabled')) {
                        if ($isCustom) {
                            $this->logger->warning(
                                "Exporting to an export disabled backend '{identity.user}@{identity.backend}' as requested.",
                                [
                                    'identity' => [
                                        'user' => $userContext->name,
                                        'backend' => $backendName,
                                    ],
                                ],
                            );
                        } else {
                            $this->logger->info("Ignoring '{identity.user}@{identity.backend}'. Export disabled.", [
                                'identity' => [
                                    'user' => $userContext->name,
                                    'backend' => $backendName,
                                ],
                            ]);
                            continue;
                        }
                    }

                    if (!isset($supported[$type])) {
                        $this->logger->error(
                            "Ignoring '{identity.user}@{identity.backend}'. Unexpected type '{type}'.",
                            [
                                'operation' => 'command.backend_config',
                                'error' => 'unexpected_backend_type',
                                'type' => $type,
                                'identity' => [
                                    'backend' => $backendName,
                                    'user' => $userContext->name,
                                ],
                                'types' => implode(', ', array_keys($supported)),
                            ],
                        );
                        continue;
                    }

                    if (null === ($url = ag($backend, 'url')) || false === is_valid_url($url)) {
                        $this->logger->error("Ignoring '{identity.user}@{identity.backend}'. Invalid URL '{url}'.", [
                            'operation' => 'command.backend_config',
                            'error' => 'invalid_url',
                            'url' => $url ?? 'None',
                            'identity' => [
                                'backend' => $backendName,
                                'user' => $userContext->name,
                            ],
                        ]);
                        continue;
                    }

                    $backend['name'] = $backendName;
                    $backends[$backendName] = $backend;
                }

                if (empty($backends)) {
                    $message = $isCustom ? '[-s, --select-backend] flag did not match any backend.' : 'No backends were found for export.';
                    $this->logger->warning("{message}. For '{identity.user}'.", [
                        'message' => $message,
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                    ]);
                    continue;
                }

                foreach ($backends as &$backend) {
                    if (null === ($name = ag($backend, 'name'))) {
                        continue;
                    }

                    $opts = ag($backend, 'options', []);

                    if ($input->getOption('ignore-date')) {
                        $opts[Options::IGNORE_DATE] = true;
                    }

                    if ($input->getOption('trace')) {
                        $opts[Options::DEBUG_TRACE] = true;
                    }

                    if ($input->getOption('dry-run')) {
                        $opts[Options::DRY_RUN] = true;
                    }

                    if ($input->getOption('timeout')) {
                        $opts['client']['timeout'] = $input->getOption('timeout');
                    }

                    if (null !== $collectProgress) {
                        $opts[Options::PROGRESS_EXPORT] = $collectProgress;
                    }

                    $backend['options'] = $opts;
                    $backend['class'] = make_backend(backend: $backend, name: $name, options: [
                        UserContext::class => $userContext,
                    ])->setLogger($this->logger);
                }

                unset($backend);

                if (false === $forceFull) {
                    $minDate = time();

                    foreach ($backends as $backend) {
                        if (null === ($lastSync = ag($backend, 'export.lastSync', null))) {
                            $this->logger->info(
                                "Using export mode for '{identity.user}@{identity.backend}'. No export last Sync date found.",
                                [
                                    'identity' => [
                                        'user' => $userContext->name,
                                        'backend' => ag($backend, 'name'),
                                    ],
                                ],
                            );

                            $export[ag($backend, 'name')] = $backend;
                            continue;
                        }

                        if (null === ag($backend, 'import.lastSync', null)) {
                            $this->logger->warning(
                                "Using export mode for '{identity.user}@{identity.backend}'. The backend metadata not imported. You need to run import to populate the database.",
                                [
                                    'identity' => [
                                        'user' => $userContext->name,
                                        'backend' => ag($backend, 'name'),
                                    ],
                                ],
                            );

                            $export[ag($backend, 'name')] = $backend;
                            continue;
                        }

                        if ($minDate > $lastSync) {
                            $minDate = $lastSync;
                        }
                    }

                    $lastSync = make_date($minDate);

                    $this->logger->notice("Loading '{identity.user}' database items that has changed since '{date}'.", [
                        'date' => (string) $lastSync,
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                    ]);

                    [$snapshot, $total, $titles] = $this->snapshotRows(
                        $userContext,
                        $lastSync->getTimestamp(),
                        true === $input->getOption('trace'),
                    );

                    if (0 === $total && [] === $export) {
                        $this->logger->notice("No play state changes detected since '{date}' for '{identity.user}'.", [
                            'date' => (string) $lastSync,
                            'identity' => [
                                'user' => $userContext->name,
                            ],
                        ]);
                        continue;
                    }

                    if (null !== $snapshot) {
                        $this->logger->info(
                            "Checking '{total}' media items for push mode compatibility for '{identity.user}'.",
                            [
                                'total' => number_format($total),
                                'identity' => ['user' => $userContext->name],
                                ...([] === $titles ? [] : ['items' => $titles]),
                            ],
                        );

                        foreach ($this->readSnapshot($snapshot) as $entity) {
                            foreach ($backends as $backend) {
                                $name = ag($backend, 'name');

                                if (null === $name) {
                                    continue;
                                }

                                if (null === ($lastSync = ag($backend, 'export.lastSync', null))) {
                                    continue;
                                }

                                if (true === ag_exists($export, $name)) {
                                    continue;
                                }

                                if (false === ag_exists($entity->getMetadata(), $name)) {
                                    $addedDate = ag(
                                        $entity->getMetadata($entity->via),
                                        iState::COLUMN_META_DATA_ADDED_AT,
                                    );
                                    $extraMargin = (int) Config::get('export.not_found');

                                    if (null === $addedDate || false === is_int($addedDate) && false === ctype_digit((string) $addedDate)) {
                                        $this->logger->info(
                                            "Ignoring '{history.id}: {history.title}' for '{identity.user}@{identity.backend}' received invalid added_at '{added_at}' date.",
                                            [
                                                'identity' => [
                                                    'user' => $userContext->name,
                                                    'backend' => $name,
                                                ],
                                                'type' => get_debug_type($addedDate),
                                                'history' => [
                                                    'id' => $entity->id,
                                                    'title' => $entity->getName(),
                                                ],
                                                'added_at' => $addedDate,
                                                'data' => $input->getOption('trace') ? $entity->getAll() : [],
                                            ],
                                        );
                                        continue;
                                    }

                                    $addedDate = (int) $addedDate;

                                    if ($lastSync > ($addedDate + $extraMargin)) {
                                        $this->logger->info(
                                            "Ignoring '{history.id}: {history.title}' for '{identity.user}@{identity.backend}' waiting period for metadata expired.",
                                            [
                                                'identity' => [
                                                    'user' => $userContext->name,
                                                    'backend' => $name,
                                                ],
                                                'history' => [
                                                    'id' => $entity->id,
                                                    'title' => $entity->getName(),
                                                ],
                                                'wait_period' => [
                                                    'added_at' => make_date($addedDate),
                                                    'extra_margin' => $extraMargin,
                                                    'last_sync_at' => make_date($lastSync),
                                                    'diff' => $lastSync - ($addedDate + $extraMargin),
                                                ],
                                            ],
                                        );

                                        continue;
                                    }

                                    if (true === ag_exists($push, $name)) {
                                        unset($push[$name]);
                                    }

                                    $this->logger->info(
                                        "Using export mode for '{identity.user}@{identity.backend}'. Backend local database entries did not have metadata for '{history.id}: {history.title}'.",
                                        [
                                            'identity' => [
                                                'user' => $userContext->name,
                                                'backend' => $name,
                                            ],
                                            'history' => [
                                                'id' => $entity->id,
                                                'title' => $entity->getName(),
                                            ],
                                        ],
                                    );

                                    $export[$name] = $backend;
                                    continue;
                                }

                                $push[$name] = $backend;
                            }
                        }
                    }
                } else {
                    $export = $backends;
                    $this->logger->notice("Not possible to use push mode when '-f, --force-full' flag is used.");
                }

                $this->logger->notice(
                    "'{identity.user}' Using push mode for '{push.total}' backends and export mode for '{export.total}' backends.",
                    [
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                        'push' => [
                            'total' => count($push),
                            'list' => implode(', ', array_keys($push)),
                        ],
                        'export' => [
                            'total' => count($export),
                            'list' => implode(', ', array_keys($export)),
                        ],
                    ],
                );

                if ([] !== $push && null !== $snapshot) {
                    $this->push($userContext, $push, $snapshot, $collectProgress);
                }
                $snapshot?->close();
                $snapshot = null;

                if (count($export) >= 1) {
                    $this->export(
                        $userContext,
                        $export,
                        $input->getOption('dry-run'),
                        $forceFull,
                        $syncRequests,
                    );
                }

                $total = count($this->queue->getQueue());

                if ($total >= 1) {
                    $this->logger->notice("Sending '{total}' change play state requests for '{identity.user}'.", [
                        'total' => $total,
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                    ]);

                    $logger = $this->logger;
                    $user = $userContext->name;

                    send_requests(
                        requests: $this->queue->getQueue(),
                        client: $this->http,
                        sync: $syncRequests,
                        logger: $this->logger,
                        opts: [
                            'ok' => static function (Request $request, iResponse $response) use ($logger, $user): array {
                                if (true === (bool) ag($request->options, 'user_data.' . Options::NO_LOGGING, false)) {
                                    return [];
                                }

                                $context = ag($request->extras, 'context', []);
                                $context['identity']['user'] = $user;
                                $context['identity']['backend'] ??= $context['backend'] ?? null;
                                $context['response']['status_code'] = $response->getStatusCode();

                                if (Status::OK !== Status::tryFrom($context['response']['status_code'])) {
                                    $logger->warning(
                                        "Request to change '{identity.user}@{identity.backend}' - '#{history.id}: {history.title}' play state returned HTTP {response.status_code}.",
                                        $context,
                                    );

                                    return [];
                                }

                                $logger->notice(
                                    "Updated '{identity.user}@{identity.backend}' - '#{history.id}: {history.title}' watch state to '{play_state}'.",
                                    $context,
                                );

                                return [];
                            },
                            'error' => static function (Request $request, Throwable $ex) use ($logger, $user): array {
                                if (true === (bool) ag($request->options, 'user_data.' . Options::NO_LOGGING, false)) {
                                    return [];
                                }

                                $context = ag($request->extras, 'context', []);
                                $context['identity']['user'] = $user;
                                $context['identity']['backend'] ??= $context['backend'] ?? null;

                                $logger->error(
                                    "Failed during '{identity.user}@{identity.backend}' request to change play state of {history.type} '#{history.id}: {history.title}'. {exception.message}",
                                    [
                                        ...$context,
                                        ...exception_log($ex),
                                    ],
                                );

                                return [];
                            },
                        ],
                    );

                    $this->logger->notice("Sent '{total}' change play state requests for '{identity.user}'.", [
                        'total' => $total,
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                    ]);
                } else {
                    $this->logger->notice("No play state changes detected for '{identity.user}'.", [
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                    ]);
                }

                if ([] !== $progressItems) {
                    $this->exportProgress($userContext, $backends, $progressItems, $syncRequests);
                }

                if (true === $input->getOption('dry-run')) {
                    continue;
                }

                foreach ($backends as $backend) {
                    if (null === ($name = ag($backend, 'name'))) {
                        continue;
                    }

                    if (false === (bool) Message::get("{$name}.has_errors", false)) {
                        $userContext->config->set(
                            "{$name}.export.lastSync",
                            max((int) ag($backend, 'export.lastSync', 0), $cursorUpdatedAt ?? time()),
                        );
                    } else {
                        $this->logger->warning(
                            "Not updating '{identity.user}@{identity.backend}' export last sync date due to errors recorded during the operation.",
                            [
                                'operation' => 'export.sync_date',
                                'error' => 'skipped_due_to_errors',
                                'identity' => [
                                    'backend' => $name,
                                    'user' => $userContext->name,
                                ],
                            ],
                        );
                    }
                }

                $userContext->config->persist();
            } catch (Throwable $e) {
                $this->logger->error(
                    "Failed during '{identity.user}' export operation. {exception.message}",
                    [
                        'identity' => [
                            'user' => $userContext->name,
                        ],
                        ...exception_log($e),
                    ],
                );
            } finally {
                $snapshot?->close();
                $this->queue->reset();
                $userContext->mapper->reset();
            }
        }

        $this->logger->notice('Using WatchState {full_version}', [
            'full_version' => get_full_version(),
        ]);

        return self::SUCCESS;
    }

    /**
     * Push entities to backends if applicable.
     *
     * @param UserContext $userContext The user context object.
     * @param array $backends An array of backends.
     * @param Stream $snapshot The local export rows.
     * @param Closure|null $collectProgress Collect resume positions for this export when requested.
     *
     * @return int The success status code.
     */
    protected function push(
        UserContext $userContext,
        array $backends,
        Stream $snapshot,
        ?Closure $collectProgress = null,
    ): int {
        $this->logger->notice("Push mode started for '{identity.user}: {backends}'.", [
            'identity' => [
                'user' => $userContext->name,
            ],
            'backends' => implode(', ', array_keys($backends)),
        ]);

        foreach ($backends as $backend) {
            $name = ag($backend, 'name');
            if (null === $name) {
                continue;
            }

            assert($backend['class'] instanceof ClientInterface, 'Backend class must implement ClientInterface.');
            $after = (int) ag($backend, 'export.lastSync', 0);
            foreach ($this->snapshotBatches($snapshot) as $batch) {
                $backend['class']->push(entities: $batch, queue: $this->queue, after: null);

                if (null !== $collectProgress) {
                    foreach ($batch as $entity) {
                        $collectProgress($entity, $name, $after);
                    }
                }
            }
        }

        $this->logger->notice("Push mode ended for '{identity.user}: {backends}'.", [
            'identity' => [
                'user' => $userContext->name,
            ],
            'backends' => implode(', ', array_keys($backends)),
        ]);

        return self::SUCCESS;
    }

    /**
     * Copy raw SQLite rows so all destinations use the same local state and no cursor stays open during HTTP.
     *
     * @return array{Stream|null,int,array<int,string>}
     */
    private function snapshotRows(UserContext $userContext, int $after, bool $trace): array
    {
        $rows = $userContext->db->getDBLayer()->query('SELECT * FROM state WHERE updated_at > :after', ['after' => $after]);
        $snapshot = null;
        $count = 0;
        $titles = [];
        $class = true === $trace ? Container::get(iState::class) : null;

        try {
            while (false !== ($row = $rows->fetch(PDO::FETCH_ASSOC))) {
                $snapshot ??= $this->openSnapshot();
                $data = serialize($row);
                $record = pack('N', strlen($data)) . $data;
                try {
                    $written = $snapshot->write($record);
                } catch (Throwable $e) {
                    // The stream exception trace can contain the raw record.
                    throw new RuntimeException('Unable to write the export snapshot. ' . $e->getMessage());
                }
                if (strlen($record) !== $written) {
                    throw new RuntimeException('Unable to write the export snapshot.');
                }
                if (null !== $class) {
                    $titles[(int) $row[iState::COLUMN_ID]] = $class::fromArray($row)->getName();
                }
                $count++;
            }
        } catch (Throwable $e) {
            $snapshot?->close();
            throw $e;
        } finally {
            $rows->closeCursor();
        }

        return [$snapshot, $count, $titles];
    }

    private function openSnapshot(): Stream
    {
        $directory = (string) Config::get('tmpDir');
        if (false === is_dir($directory) || false === is_writable($directory)) {
            throw new RuntimeException('The temporary directory is unavailable for export.');
        }

        $path = @tempnam($directory, 'export-');
        if (false === $path) {
            throw new RuntimeException('Unable to create a temporary export snapshot.');
        }

        $resource = @fopen($path, 'w+b');
        // Keep the file open without leaving a copy of the records on disk after an interruption.
        if (false === @unlink($path)) {
            if (is_resource($resource)) {
                fclose($resource);
            }
            throw new RuntimeException('Unable to unlink the temporary export snapshot.');
        }
        if (false === $resource) {
            throw new RuntimeException('Unable to open the temporary export snapshot.');
        }

        return new Stream($resource);
    }

    /** @return Generator<int,iState> */
    private function readSnapshot(Stream $snapshot): Generator
    {
        $snapshot->rewind();
        $class = Container::get(iState::class);
        while (true) {
            $header = $snapshot->read(4);
            if ('' === $header && true === $snapshot->eof()) {
                return;
            }
            if (4 !== strlen($header)) {
                throw new RuntimeException('The export snapshot ended before a complete row was read.');
            }
            $length = unpack('Nlength', $header)['length'];
            $data = $snapshot->read($length);
            if ($length !== strlen($data)) {
                throw new RuntimeException('The export snapshot ended before a complete row was read.');
            }
            $row = unserialize($data, ['allowed_classes' => false]);
            if (false === is_array($row)) {
                throw new RuntimeException('Invalid row in the export snapshot.');
            }

            yield $class::fromArray($row);
        }
    }

    /** @return Generator<int,array<int,iState>> */
    private function snapshotBatches(Stream $snapshot): Generator
    {
        $batch = [];
        foreach ($this->readSnapshot($snapshot) as $key => $entity) {
            $batch[$key] = $entity;
            if (self::PUSH_BATCH_SIZE === count($batch)) {
                yield $batch;
                $batch = [];
            }
        }

        if ([] !== $batch) {
            yield $batch;
        }
    }

    /**
     * Fallback to export mode if push mode is not supported for the backend.
     *
     * @param UserContext $userContext The user context object.
     * @param array $backends An array of backends to export data to.
     * @param bool $inDryMode Whether the command is in dry mode.
     * @param bool $isFull Whether the command is in full mode.
     */
    protected function export(
        UserContext $userContext,
        array $backends,
        bool $inDryMode,
        bool $isFull,
        bool $syncRequests = false,
    ): void {
        $this->logger->notice("Export mode started for '{identity.user}@{backends}'.", [
            'identity' => [
                'user' => $userContext->name,
            ],
            'backends' => implode(', ', array_keys($backends)),
        ]);

        $this->logger->notice(
            message: "Preloading user '{identity.user}: {mapper}' data. Memory usage '{memory.now}'.",
            context: [
                'identity' => [
                    'user' => $userContext->name,
                ],
                'mapper' => after_last($userContext->mapper::class, '\\'),
                'memory' => [
                    'now' => get_memory_usage(),
                    'peak' => get_peak_memory_usage(),
                ],
            ],
        );

        $time = microtime(true);
        $userContext->mapper->reset()->loadData();

        $this->logger->notice(
            message: "Preloading user '{identity.user}: {mapper}' data completed in '{duration}s'. Memory usage '{memory.now}'.",
            context: [
                'identity' => [
                    'user' => $userContext->name,
                ],
                'mapper' => after_last($userContext->mapper::class, '\\'),
                'duration' => round(microtime(true) - $time, 4),
                'memory' => [
                    'now' => get_memory_usage(),
                    'peak' => get_peak_memory_usage(),
                ],
            ],
        );

        $requests = [];

        foreach ($backends as $backend) {
            if (null === ($name = ag($backend, 'name'))) {
                continue;
            }

            $after = true === $isFull ? null : ag($backend, 'export.lastSync', null);

            if (null === $after) {
                $this->logger->notice("Exporting play state to '{identity.user}@{identity.backend}'.", [
                    'identity' => [
                        'backend' => $name,
                        'user' => $userContext->name,
                    ],
                ]);
            } else {
                $after = make_date($after);
                $this->logger->notice("Exporting play state changes since '{date}' to '{identity.user}@{identity.backend}'.", [
                    'identity' => [
                        'backend' => $name,
                        'user' => $userContext->name,
                    ],
                    'date' => (string) $after,
                ]);
            }

            assert($backend['class'] instanceof ClientInterface, 'Backend class must implement ClientInterface.');
            array_push($requests, ...$backend['class']->export($userContext->mapper, $this->queue, $after));
        }

        $start = microtime(true);
        $this->logger->notice("Sending '{total}' play state comparison {sync}requests for '{identity.user}'.", [
            'total' => count($requests),
            'identity' => [
                'user' => $userContext->name,
            ],
            'sync' => true === $syncRequests ? 'sync ' : '',
        ]);

        send_requests(requests: $requests, client: $this->http, sync: $syncRequests, logger: $this->logger);

        $this->logger->notice("Export mode ended for '{identity.user}: {backends}' in '{duration}'s.", [
            'identity' => [
                'user' => $userContext->name,
            ],
            'backends' => implode(', ', array_keys($backends)),
            'duration' => round(microtime(true) - $start, 4),
        ]);
    }

    /**
     * Export matched resume positions after all played and unplayed writes finish.
     *
     * @param array<string,array{name:string,class:ClientInterface}> $backends
     * @param array<string,array<string|int,iState>> $itemsByBackend
     */
    private function exportProgress(
        UserContext $userContext,
        array $backends,
        array $itemsByBackend,
        bool $syncRequests,
    ): void {
        $queue = new QueueRequests();

        foreach ($backends as $name => $backend) {
            $items = $itemsByBackend[$name] ?? [];
            if ([] === $items) {
                continue;
            }

            $context = [
                'operation' => 'export.progress',
                'identity' => ['user' => $userContext->name, 'backend' => $name],
                'stats' => ['matched' => count($items)],
            ];

            $this->logger->notice(
                "Checking '{stats.matched}' matched items for watch progress export to '{identity.user}@{identity.backend}'.",
                $context,
            );

            try {
                $backend['class']->progress($items, $queue);
            } catch (Throwable $e) {
                Message::add("{$name}.has_errors", true);
                $this->logger->error(
                    "Failed to prepare watch progress export to '{identity.user}@{identity.backend}'. {exception.message}",
                    [...$context, ...exception_log($e), 'error' => 'progress_export_failed'],
                );
            }
        }

        send_requests(requests: $queue->getQueue(), client: $this->http, sync: $syncRequests, logger: $this->logger);
    }

    private function in_array(array $list, string $search): bool
    {
        return array_any($list, static fn($item) => str_starts_with($search, $item));
    }

    private function getCursor(UserContext $userContext): ?int
    {
        $stmt = $userContext
            ->db
            ->getDBLayer()
            ->query('SELECT MAX(' . iState::COLUMN_UPDATED_AT . ') FROM state');

        if (false === ($max = $stmt->fetchColumn())) {
            return null;
        }

        return null === $max ? null : (int) $max;
    }
}
