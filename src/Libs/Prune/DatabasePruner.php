<?php

declare(strict_types=1);

namespace App\Libs\Prune;

use App\Libs\Attributes\Cli\Prune;
use App\Libs\Database\DBLayer;
use App\Libs\Options;
use App\Model\Events\EventsTable;
use Psr\Log\LoggerInterface as iLogger;

#[Prune(name: 'Database Pruner', cron: '0 */12 * * *', desc: 'Remove expired records and reclaim disk space.')]
final class DatabasePruner
{
    public function __construct(
        private readonly iLogger $logger,
        private readonly DBLayer $db,
    ) {}

    public function __invoke(bool $execute): void
    {
        $before = make_date(strtotime('-7 DAYS'));
        $playlistBefore = strtotime('-90 DAYS');

        $this->logger->debug('Scanning for expired database records.', [
            'operation' => 'prune.database',
            'execute' => $execute,
        ]);

        if (true !== $execute) {
            $eventsStmt = $this->db->query(
                'SELECT COUNT(*) AS count FROM '
                . EventsTable::TABLE_NAME
                . ' WHERE '
                . EventsTable::COLUMN_CREATED_AT
                . ' < datetime(:before)',
                ['before' => $before->format('Y-m-d')],
            );
            $eventsCount = (int) ($eventsStmt->fetchColumn() ?? 0);

            $playlistsStmt = $this->db->query(
                'SELECT COUNT(*) AS count FROM playlists WHERE deleted_at IS NOT NULL AND deleted_at < :before',
                ['before' => $playlistBefore],
            );
            $playlistCount = (int) ($playlistsStmt->fetchColumn() ?? 0);

            if (1 > $eventsCount && 1 > $playlistCount) {
                $this->logger->debug('No expired database records found.', [
                    'operation' => 'prune.database',
                    'error' => 'no_expired_records',
                ]);
                return;
            }

            $this->logger->info(
                "Found '{events}' expired events and '{playlists}' deleted playlist snapshots.",
                [
                    'operation' => 'prune.database',
                    'events' => $eventsCount,
                    'playlists' => $playlistCount,
                ],
            );

            return;
        }

        $eventsStmt = $this->db->query(
            'DELETE FROM ' . EventsTable::TABLE_NAME . ' WHERE ' . EventsTable::COLUMN_CREATED_AT . ' < datetime(:before)',
            ['before' => $before->format('Y-m-d')],
        );

        $eventsCount = $eventsStmt->rowCount();

        $playlistStmt = $this->db->query(
            'DELETE FROM playlists WHERE deleted_at IS NOT NULL AND deleted_at < :before',
            ['before' => $playlistBefore],
        );

        $playlistCount = $playlistStmt->rowCount();

        if (1 > $eventsCount && 1 > $playlistCount) {
            $this->logger->debug('No expired database records to remove.', [
                'operation' => 'prune.database',
                'error' => 'no_expired_records',
            ]);
        } else {
            $this->logger->info(
                "Pruned '{events}' expired events and '{playlists}' deleted playlist snapshots.",
                [
                    'operation' => 'prune.database',
                    'events' => $eventsCount,
                    'playlists' => $playlistCount,
                ],
            );
        }

        $this->compact();
    }

    private function compact(): void
    {
        if ('sqlite' !== $this->db->getDriver()) {
            return;
        }

        $pageCount = (int) $this->db->query('PRAGMA page_count')->fetchColumn();
        $freePages = (int) $this->db->query('PRAGMA freelist_count')->fetchColumn();
        if (0 === $freePages || $pageCount > (2 * $freePages)) {
            return;
        }

        $this->logger->info("Compacting the SQLite database. It has '{pages.free}' free pages out of '{pages.total}'.", [
            'operation' => 'prune.database_vacuum',
            'pages' => ['free' => $freePages, 'total' => $pageCount],
        ]);

        $busyTimeout = (int) $this->db->query('PRAGMA busy_timeout')->fetchColumn();
        $this->db->exec('PRAGMA busy_timeout = 0');
        try {
            $this->db->exec('VACUUM', [Options::FAIL_FAST_ON_LOCK => true]);
            $this->db->query('PRAGMA wal_checkpoint(TRUNCATE)', options: [Options::FAIL_FAST_ON_LOCK => true])->closeCursor();
        } finally {
            $this->db->exec("PRAGMA busy_timeout = {$busyTimeout}");
        }

        $this->logger->info(
            "Compacted the SQLite database from '{pages.before}' to '{pages.after}' pages.",
            [
                'operation' => 'prune.database_vacuum',
                'pages' => [
                    'before' => $pageCount,
                    'after' => (int) $this->db->query('PRAGMA page_count')->fetchColumn(),
                ],
            ],
        );
    }
}
