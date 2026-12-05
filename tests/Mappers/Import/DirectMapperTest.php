<?php

declare(strict_types=1);

namespace Tests\Mappers\Import;

use App\Libs\Config;
use App\Libs\ConfigFile;
use App\Libs\Container;
use App\Libs\Entity\StateEntity;
use App\Libs\Entity\StateInterface as iState;
use App\Libs\Mappers\Import\DirectMapper;
use App\Libs\Mappers\ImportInterface;
use App\Libs\Message;
use App\Libs\Options;
use App\Libs\UserContext;
use App\Listeners\ProcessProgressEvent;
use App\Model\Events\EventsRepository;
use App\Model\Events\EventsTable;
use App\Model\Events\EventStatus;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Psr16Cache;

class DirectMapperTest extends MapperAbstract
{
    protected function setupMapper(): ImportInterface
    {
        $mapper = new DirectMapper($this->logger, $this->db, cache: new Psr16Cache(new NullAdapter()));
        $mapper->setOptions(options: ['class' => new StateEntity([])]);
        return $mapper;
    }

    #[DataProvider('batchUsers')]
    public function test_batch_progress(string $user): void
    {
        $main = 'main' === $user;
        $db = $main ? $this->db : $this->createDb($this->logger);
        $journal = Container::get(EventsRepository::class);
        $local = $main ? $journal : new EventsRepository($db->getDBLayer());
        $cache = new Psr16Cache(new NullAdapter());
        $mapper = new UserContext(
            name: $user,
            config: ConfigFile::open(self::$tmpPath . '/servers.yaml', 'yaml', autoCreate: true),
            mapper: new DirectMapper($this->logger, $db, $cache)->setOptions(['class' => new StateEntity([])]),
            cache: $cache,
            db: $db,
        )->mapper;
        self::assertInstanceOf(DirectMapper::class, $mapper);

        $movie = new StateEntity($this->testMovie);
        $movie->watched = 0;
        $movie->setMeta(iState::COLUMN_WATCHED, 0, $movie->via);
        $movie->setMeta(iState::COLUMN_META_DATA_PROGRESS, 0, $movie->via);
        $db->insert($movie);
        $mapper->loadData();
        $report = clone $movie;
        $report->setMeta(iState::COLUMN_META_DATA_PROGRESS, 120000, $report->via);
        $batch = [['entity' => $report, 'opts' => []]];
        $criteria = [EventsTable::COLUMN_EVENT => ProcessProgressEvent::NAME];
        $stop = new RuntimeException('Import interrupted.');

        $this->checkException(
            static fn() => $mapper->addBatch($batch, static function (Closure $apply) use ($db, $stop): void {
                $db->transactional(static function () use ($apply, $stop): void {
                    $apply();
                    throw $stop;
                });
            }),
            'An interrupted transaction must roll back the progress and the event.',
            $stop,
        );
        self::assertSame(0, (int) $db->get($movie)->getMetadata($movie->via)[iState::COLUMN_META_DATA_PROGRESS]);
        self::assertSame([], $local->findAll($criteria));
        $mapper->reset()->loadData();

        $this->checkException(
            static fn() => $mapper->addBatch($batch, static function (Closure $apply) use ($db, $stop): void {
                $db->transactional($apply);
                throw $stop;
            }),
            'The event must survive an interruption after the state commits.',
            $stop,
        );
        self::assertSame(120000, (int) $db->get($movie)->getMetadata($movie->via)[iState::COLUMN_META_DATA_PROGRESS]);
        $committed = $local->findAll($criteria);
        self::assertCount(1, $committed);
        self::assertSame($movie->id, $committed[0]->event_data[iState::COLUMN_ID]);
        self::assertSame($user, $committed[0]->options[Options::CONTEXT_USER]);

        if (false === $main) {
            self::assertSame([], $journal->findAll($criteria));
            $journal->publishImportProgress($committed);
            $delivered = $journal->findById($committed[0]->id);
            $delivered->status = EventStatus::SUCCESS;
            $journal->save($delivered);
        }

        $mapper->reset()->loadData();
        $mapper->publishImportProgress();
        $mapper->addBatch($batch, $db->transactional(...));
        $mapper->commit();

        $events = $journal->findAll($criteria);
        self::assertCount(1, $events);
        self::assertSame($committed[0]->id, $events[0]->id);
        self::assertSame($main ? EventStatus::PENDING : EventStatus::SUCCESS, $events[0]->status);
        if (false === $main) {
            self::assertSame([], $local->findAll($criteria));
        }
    }

    /** @return array<string,array{string}> */
    public static function batchUsers(): array
    {
        return ['main' => ['main'], 'secondary' => ['alice']];
    }

    public function test_get_fully_loaded_conditions(): void
    {
        $movie = new StateEntity($this->testMovie);
        $episode = new StateEntity($this->testEpisode);

        $this->mapper->loadData();
        $this->db->commit([$movie, $episode]);

        self::assertSame($movie->id, $this->mapper->get(new StateEntity($this->testMovie))->id);
        self::assertSame($episode->id, $this->mapper->get(new StateEntity($this->testEpisode))->id);
    }

    public function test_has_fully_loaded_conditions(): void
    {
        $episode = new StateEntity($this->testEpisode);

        $this->mapper->loadData();
        $this->db->commit([$episode]);

        self::assertTrue($this->mapper->has(new StateEntity($this->testEpisode)));
    }

    public function test_add_timestamps_now(): void
    {
        $before = time();
        $this->testMovie[iState::COLUMN_UPDATED] = $before - 86_400;

        $entity = new StateEntity($this->testMovie);
        $this->mapper->add($entity);

        $stored = $this->db->get($entity);

        self::assertNotNull($stored);
        self::assertSame($this->testMovie[iState::COLUMN_UPDATED], $stored->updated);
        self::assertGreaterThanOrEqual($before, $stored->created_at);
        self::assertGreaterThanOrEqual($before, $stored->updated_at);
    }

    /**
     * Stale metadata alone must not take the writer.
     */
    public function test_stale_batch(): void
    {
        $stored = new StateEntity($this->testMovie);
        $this->db->commit([$stored]);
        $mapper = $this->mapper;
        self::assertInstanceOf(DirectMapper::class, $mapper);
        $mapper->loadData();

        $report = new StateEntity($this->testMovie);
        $report->setMeta(iState::COLUMN_YEAR, '2021');
        $batch = [['entity' => $report, 'opts' => [Options::AFTER => make_date($report->updated + 1)]]];
        $transactions = 0;
        $write = function (Closure $apply) use (&$transactions): void {
            $transactions++;
            $this->db->transactional($apply);
        };

        $mapper->addBatch($batch, $write);

        self::assertSame(0, $transactions);
        self::assertSame(1, Message::get("{$report->via}.movie.ignored_not_played_since_last_sync"));
        self::assertSame('2020', ag($this->db->get($stored)->getMetadata($stored->via), iState::COLUMN_YEAR));

        $mapper->setOptions([Options::MAPPER_ALWAYS_UPDATE_META => true]);
        $mapper->addBatch($batch, $write);

        self::assertSame(1, $transactions);
        self::assertSame('2021', ag($this->db->get($stored)->getMetadata($stored->via), iState::COLUMN_YEAR));
    }

    public function test_tainted_progress(): void
    {
        $this->testMovie[iState::COLUMN_WATCHED] = 0;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_META_DATA_PROGRESS] = 100;
        $testMovie = new StateEntity($this->testMovie);

        $this->mapper->add($testMovie);
        $this->mapper->commit();
        $this->mapper->reset()->loadData();

        $progressEventCalled = false;
        $progressCallback = function () use (&$progressEventCalled) {
            $progressEventCalled = true;
        };

        $updatedMovie = clone $testMovie;
        $updatedMovie->watched = 0;
        $metadata = $updatedMovie->getMetadata();
        $metadata[$testMovie->via][iState::COLUMN_META_DATA_PROGRESS] = 120000;
        $updatedMovie->metadata = $metadata;
        $updatedMovie->setIsTainted(true);

        $this->mapper->add($updatedMovie, [Options::STATE_PROGRESS_EVENT => $progressCallback]);
        $this->mapper->commit();

        $this->assertTrue(
            $progressEventCalled,
            'Progress event callback should be called when progress changes significantly',
        );

        $this->mapper->reset()->loadData();
        $stored = $this->mapper->get($updatedMovie);
        $storedProgress = (int) ag($stored->getMetadata($testMovie->via), iState::COLUMN_META_DATA_PROGRESS, 0);
        $this->assertSame(
            120000,
            $storedProgress,
            'Progress should be saved to database when progress event is triggered',
        );
    }

    #[DataProvider('progressCases')]
    public function test_progress_minimum(string $mode, int $minimum, bool $expected): void
    {
        Config::save('progress.minimum', $minimum);
        $this->testMovie[iState::COLUMN_WATCHED] = 0;
        $this->testMovie[iState::COLUMN_UPDATED] = 200;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_WATCHED] = 0;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_META_DATA_PROGRESS] = 0;
        $entity = new StateEntity($this->testMovie);

        if ('new' !== $mode) {
            $this->db->commit([$entity]);
            $this->mapper->loadData();
        }

        $entity = clone $entity;
        $entity->updated = 'old' === $mode ? 100 : 300;
        $entity->setMeta(iState::COLUMN_META_DATA_PROGRESS, 1852000);
        $entity->setIsTainted('tainted' === $mode);
        $calls = 0;

        $this->mapper->add($entity, [
            Options::STATE_PROGRESS_EVENT => static function () use (&$calls): void {
                $calls++;
            },
        ]);
        $this->mapper->commit();

        self::assertSame($expected ? 1 : 0, $calls);
        self::assertCount(
            $expected ? 1 : 0,
            Container::get(EventsRepository::class)->findAll([
                EventsTable::COLUMN_EVENT => ProcessProgressEvent::NAME,
            ]),
        );
    }

    /**
     * @return array<string,array{string,int,bool}>
     */
    public static function progressCases(): array
    {
        $cases = [];
        foreach (['new', 'old', 'current', 'tainted'] as $mode) {
            $cases[$mode . '_allowed'] = [$mode, 60000, true];
            $cases[$mode . '_below'] = [$mode, 43200000, false];
            $cases[$mode . '_at_minimum'] = [$mode, 1852000, false];
        }

        return $cases;
    }

    public function test_minimum_keeps_watched_sync(): void
    {
        Config::save('progress.minimum', 43200000);
        $this->testMovie[iState::COLUMN_WATCHED] = 0;
        $this->testMovie[iState::COLUMN_UPDATED] = 200;
        $entity = new StateEntity($this->testMovie);
        $this->db->commit([$entity]);
        $this->mapper->loadData();

        $entity = clone $entity;
        $entity->watched = 1;
        $entity->updated = 300;
        $entity->setMeta(iState::COLUMN_WATCHED, 1);
        $entity->setMeta(iState::COLUMN_META_DATA_PROGRESS, 1852000);
        $states = 0;
        $progress = 0;

        $this->mapper->add($entity, [
            Options::STATE_UPDATE_EVENT => static function () use (&$states): void {
                $states++;
            },
            Options::STATE_PROGRESS_EVENT => static function () use (&$progress): void {
                $progress++;
            },
        ]);
        $this->mapper->commit();

        self::assertSame(1, $states);
        self::assertSame(0, $progress);
        self::assertTrue($this->db->get($entity)->isWatched());
        self::assertCount(0, Container::get(EventsRepository::class)->findAll([
            EventsTable::COLUMN_EVENT => ProcessProgressEvent::NAME,
        ]));
    }

    public function test_full_preload_matches_external_row(): void
    {
        $this->mapper->loadData();

        $stored = new StateEntity($this->testMovie);
        $this->db->commit([$stored]);

        $this->mapper->add(new StateEntity($this->testMovie));

        self::assertSame($stored->id, $this->mapper->get(new StateEntity($this->testMovie))->id);
        self::assertSame(0, $this->mapper->commit()[iState::TYPE_MOVIE]['added']);
        self::assertCount(1, $this->db->find($stored));
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function test_skip_state_conflict(): void
    {
        $currentTime = time();
        $this->testMovie[iState::COLUMN_WATCHED] = 1;
        $this->testMovie[iState::COLUMN_UPDATED] = $currentTime - 7200;
        $testMovie = new StateEntity($this->testMovie);

        $this->mapper->add($testMovie);
        $this->mapper->commit();
        $this->mapper->reset()->loadData();

        $progressEventCallCount = 0;
        $progressCallback = function () use (&$progressEventCallCount) {
            $progressEventCallCount++;
        };

        $skipStateCallCount = 0;
        $skipStateEntity = null;
        $skipStateCallback = function (iState $entity) use (&$skipStateCallCount, &$skipStateEntity) {
            $skipStateCallCount++;
            $skipStateEntity = $entity;
        };

        $testMovie->watched = 0;
        $testMovie->updated = $currentTime - 3600;
        $afterDate = new \DateTimeImmutable('@' . ($currentTime - 1800));

        $this->mapper->add($testMovie, [
            'after' => $afterDate,
            Options::STATE_PROGRESS_EVENT => $progressCallback,
            Options::ON_SKIP_STATE => $skipStateCallback,
        ]);
        $this->mapper->commit();

        $this->assertSame(
            1,
            $skipStateCallCount,
            'ON_SKIP_STATE callback should be called exactly once when SKIP_STATE is auto-set by DirectMapper',
        );

        /** @var iState $skipStateEntity */
        $this->assertNotNull($skipStateEntity, 'Entity should be passed to ON_SKIP_STATE callback');
        $this->assertTrue($skipStateEntity->isTainted(), 'Entity should be marked as tainted');
        $this->assertSame(0, $skipStateEntity->watched, 'Entity watch state should be 0 (unwatched)');

        $this->assertSame(
            0,
            $progressEventCallCount,
            'Progress event should NOT be called in SKIP_STATE scenario (no progress change + SKIP_STATE blocks events)',
        );

        $this->mapper->reset()->loadData();
        $stored = $this->mapper->get($testMovie);
        $this->assertNotNull($stored, 'Item should be stored in the database');

        $this->assertSame(
            1,
            $stored->watched,
            'Watch state should remain unchanged (1) because tainted processing only updates metadata',
        );

        $storedMetadata = $stored->getMetadata($testMovie->via);
        $this->assertNotEmpty(
            $storedMetadata,
            'Metadata should exist for the backend',
        );

        $this->assertArrayHasKey(
            iState::COLUMN_META_DATA_PLAYED_AT,
            $storedMetadata,
            'PLAYED_AT should be set in metadata during SKIP_STATE scenario',
        );
    }

    #[DataProvider('replayCases')]
    public function test_watched_progress_replay(int $minimum, bool $expected): void
    {
        $threshold = Config::get('progress.threshold');
        $minThreshold = Config::get('progress.minThreshold');

        Config::save('progress.threshold', 180);
        Config::save('progress.minThreshold', 180);
        Config::save('progress.minimum', $minimum);

        try {
            $now = time();
            $this->testMovie[iState::COLUMN_WATCHED] = 1;
            $this->testMovie[iState::COLUMN_UPDATED] = $now - 3600;
            $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_WATCHED] = 1;
            $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_META_DATA_PROGRESS] = 0;
            $this->testMovie[iState::COLUMN_EXTRA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_EXTRA_DATE] = $now - 3600;

            $testMovie = new StateEntity($this->testMovie);
            $this->mapper->add($testMovie);
            $this->mapper->commit();
            $this->mapper->reset()->loadData();

            $stored = $this->mapper->get($testMovie);
            $this->assertNotNull($stored);

            $progressCalls = 0;
            $stateCalls = 0;
            $progressEntity = null;

            $updatedMovie = clone $stored;
            $updatedMovie->watched = 1;
            $updatedMovie->updated = $now - 3600;
            $metadata = $updatedMovie->getMetadata();
            $metadata[$updatedMovie->via][iState::COLUMN_WATCHED] = 1;
            $metadata[$updatedMovie->via][iState::COLUMN_META_DATA_PROGRESS] = 120000;
            $updatedMovie->metadata = $metadata;
            $extra = $updatedMovie->getExtra();
            $extra[$updatedMovie->via][iState::COLUMN_EXTRA_EVENT] = 'media.stop';
            $extra[$updatedMovie->via][iState::COLUMN_EXTRA_DATE] = $now;
            $updatedMovie->extra = $extra;
            $updatedMovie->setIsTainted(true);

            $this->mapper->add($updatedMovie, [
                Options::REPLAY_PROGRESS => true,
                Options::STATE_UPDATE_EVENT => static function () use (&$stateCalls): void {
                    $stateCalls++;
                },
                Options::STATE_PROGRESS_EVENT => static function (iState $entity) use (&$progressCalls, &$progressEntity): void {
                    $progressCalls++;
                    $progressEntity = $entity;
                },
            ]);
            $this->mapper->commit();

            $this->mapper->reset()->loadData();
            $result = $this->mapper->get($updatedMovie);

            $this->assertNotNull($result);
            $this->assertSame($expected ? 0 : 1, $result->watched);
            $this->assertSame($expected ? '0' : '1', (string) ag($result->getMetadata($updatedMovie->via), iState::COLUMN_WATCHED));
            $this->assertSame(120000, (int) ag($result->getMetadata($updatedMovie->via), iState::COLUMN_META_DATA_PROGRESS));
            $this->assertSame(0, $stateCalls);
            $this->assertSame($expected ? 1 : 0, $progressCalls);
            if (true === $expected) {
                $this->assertInstanceOf(iState::class, $progressEntity);
                $this->assertTrue($progressEntity->getContext(Options::REPLAY_PROGRESS, false));
            } else {
                $this->assertNull($progressEntity);
            }

            $events = Container::get(EventsRepository::class)->findAll([
                EventsTable::COLUMN_EVENT => ProcessProgressEvent::NAME,
            ]);

            $this->assertCount($expected ? 1 : 0, $events);
            if (true === $expected) {
                $this->assertTrue((bool) ag($events[0]->options, Options::REPLAY_PROGRESS, false));
            }
        } finally {
            Config::save('progress.threshold', $threshold);
            Config::save('progress.minThreshold', $minThreshold);
        }
    }

    /**
     * @return array<string,array{int,bool}>
     */
    public static function replayCases(): array
    {
        return [
            'allowed' => [60000, true],
            'below' => [43200000, false],
            'at_minimum' => [120000, false],
        ];
    }

    /**
     * Test force-full mode bypasses timestamp check and updates watch state
     *
     * @throws \DateMalformedStringException
     */
    public function test_force_full_old_ts(): void
    {
        $currentTime = time();
        // Local DB has item as unplayed, updated recently
        $this->testMovie[iState::COLUMN_WATCHED] = 0;
        $this->testMovie[iState::COLUMN_UPDATED] = $currentTime - 1800; // 30 mins ago
        $testMovie = new StateEntity($this->testMovie);

        $this->mapper->add($testMovie);
        $this->mapper->commit();
        $this->mapper->reset()->loadData();

        // Backend reports item as played, but with OLD timestamp (1 year ago)
        $testMovie->watched = 1;
        $testMovie->updated = $currentTime - 31536000; // 1 year ago
        $metadata = $testMovie->getMetadata();
        $metadata[$testMovie->via][iState::COLUMN_META_DATA_PLAYED_AT] = $testMovie->updated;
        $testMovie->metadata = $metadata;

        // Import with FORCE_FULL option (as backend would pass it)
        $this->mapper->add($testMovie, [Options::FORCE_FULL => true]);
        $this->mapper->commit();

        $this->mapper->reset()->loadData();
        $stored = $this->mapper->get($testMovie);
        $this->assertNotNull($stored, 'Item should be stored in the database');

        $this->assertSame(
            1,
            $stored->watched,
            'Watch state should be updated to 1 (played) in force-full mode despite old remote timestamp',
        );

        $storedMetadata = $stored->getMetadata($testMovie->via);
        $this->assertArrayHasKey(
            iState::COLUMN_META_DATA_PLAYED_AT,
            $storedMetadata,
            'PLAYED_AT should be set in metadata',
        );
        $this->assertSame(
            $testMovie->updated,
            $storedMetadata[iState::COLUMN_META_DATA_PLAYED_AT],
            'PLAYED_AT should match the remote timestamp',
        );
    }

    public function test_untainted_unwatch_update(): void
    {
        $currentTime = time();

        $this->testMovie[iState::COLUMN_WATCHED] = 1;
        $this->testMovie[iState::COLUMN_UPDATED] = $currentTime;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_ID] = 121;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_WATCHED] = 1;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_META_DATA_ADDED_AT] = $currentTime;
        $this->testMovie[iState::COLUMN_META_DATA][$this->testMovie[iState::COLUMN_VIA]][iState::COLUMN_META_DATA_PLAYED_AT] =
            $currentTime - 100;

        $testMovie = new StateEntity($this->testMovie);

        $this->mapper->add($testMovie);
        $this->mapper->commit();
        $this->mapper->reset()->loadData();

        $stored = $this->mapper->get($testMovie);
        $this->assertSame(1, $stored->watched, 'Initial state should be watched');

        $updateMovie = clone $testMovie;
        $updateMovie->watched = 0;
        $updateMovie->updated = $currentTime;

        $metadata = $updateMovie->getMetadata();
        $metadata[$updateMovie->via][iState::COLUMN_WATCHED] = 0;
        $metadata[$updateMovie->via][iState::COLUMN_META_DATA_PLAYED_AT] = $currentTime;
        $updateMovie->metadata = $metadata;

        $this->mapper->add($updateMovie);
        $this->mapper->commit();

        $this->mapper->reset()->loadData();
        $result = $this->mapper->get($updateMovie);
        $this->assertSame(0, $result->watched, 'Item should be marked as unwatched');
    }
}
