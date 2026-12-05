<?php

declare(strict_types=1);

namespace Tests\Libs\Prune;

use App\Libs\Config;
use App\Libs\Container;
use App\Libs\Prune\DatabasePruner;
use App\Libs\Prune\MediaHealthReportPruner;
use App\Libs\TestCase;
use PDO;

final class DatabasePrunerTest extends TestCase
{
    public function test_report_prune_vacuum(): void
    {
        $this->initTempApp();
        Config::save('media_health.path', self::$tmpPath . '/media-health');
        $database = (string) Config::get('database.file');
        $pdo = ensure_migration($database)->getDBLayer()->getBackend();
        self::assertSame('wal', $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn());
        Container::getContainer()->addShared(PDO::class, $pdo, overwrite: true);

        $pdo->exec(<<<SQL
            INSERT INTO media_health_reports (id, status, generated_at, completed_at)
            VALUES (1, 'completed', 1, 1), (2, 'completed', 2, 2),
                   (3, 'failed', 3, 3), (4, 'failed', 4, 4), (5, 'running', 5, NULL);
            INSERT INTO media_health_report_items (report_id, state_id, type, title, status, severity, confidence, backend_count, expected_backend_count, signals)
            VALUES (1, 1, 'movie', 'Synthetic Movie', 'healthy', 0, 100, 1, 1, json_object('fixture', hex(zeroblob(524288)))),
                   (2, 1, 'movie', 'Synthetic Movie', 'healthy', 0, 100, 1, 1, '{}');
            SQL);
        $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->closeCursor();
        $bytes = filesize($database);

        $reportPruner = Container::get(MediaHealthReportPruner::class);
        self::assertSame(1, Config::get('media_health.keep'));
        $reportPruner(false);
        self::assertSame(5, (int) $pdo->query('SELECT count(*) FROM media_health_reports')->fetchColumn());
        $reportPruner(true);
        self::assertSame([2, 4, 5], $pdo->query('SELECT id FROM media_health_reports ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame([2], $pdo->query('SELECT report_id FROM media_health_report_items')->fetchAll(PDO::FETCH_COLUMN));

        $databasePruner = Container::get(DatabasePruner::class);
        $free = (int) $pdo->query('PRAGMA freelist_count')->fetchColumn();
        self::assertGreaterThan(0, $free);
        $databasePruner(false);
        self::assertSame($free, (int) $pdo->query('PRAGMA freelist_count')->fetchColumn());
        $databasePruner(true);
        self::assertSame(0, (int) $pdo->query('PRAGMA freelist_count')->fetchColumn());
        clearstatcache();
        self::assertLessThan($bytes, filesize($database));
        self::assertSame(0, filesize($database . '-wal'));
        self::assertSame(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
    }
}
