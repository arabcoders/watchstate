<?php

declare(strict_types=1);

namespace App\Model\Events;

use App\Libs\Options;
use App\Model\Base\Traits\UsesBasicRepository;
use App\Model\Events\Event as EntityItem;
use App\Model\Events\EventsTable as EntityTable;
use RuntimeException;

class EventsRepository
{
    use UsesBasicRepository;

    protected string $table = EntityTable::TABLE_NAME;
    protected string $primaryKey = EntityTable::TABLE_PRIMARY_KEY;

    public function getObject(array $row, bool $isCustom = false, array $opts = []): EntityItem
    {
        return new EntityItem($row, $isCustom, $opts);
    }

    public function findOne(array $criteria): ?EntityItem
    {
        return $this->_findOne($criteria);
    }

    public function findById(string $id): ?EntityItem
    {
        return $this->_findOne([$this->primaryKey => $id]);
    }

    /**
     * Find events that explicitly reference a user-scoped history record.
     *
     * @return array<EntityItem>
     */
    public function findRelatedHistory(string $historyId, string $user): array
    {
        $sql = <<<'SQL'
            SELECT DISTINCT events.*
            FROM events
            WHERE (
                event IN ('on_push', 'on_progress')
                AND CAST(json_extract(event_data, '$.id') AS TEXT) = :history_id
                AND CAST(json_extract(options, '$.CONTEXT_USER') AS TEXT) = :user
            ) OR (
                CAST(COALESCE(
                    json_extract(event_data, '$."history.id"'),
                    json_extract(event_data, '$.history.id')
                ) AS TEXT) = :history_id
                AND CAST(COALESCE(
                    json_extract(event_data, '$."identity.user"'),
                    json_extract(event_data, '$.identity.user')
                ) AS TEXT) = :user
            ) OR EXISTS (
                SELECT 1
                FROM json_each(events.logs) AS event_log
                WHERE json_valid(event_log.value)
                  AND CAST(COALESCE(
                      json_extract(event_log.value, '$.fields."history.id"'),
                      json_extract(event_log.value, '$.fields.history.id')
                  ) AS TEXT) = :history_id
                  AND CAST(COALESCE(
                      json_extract(event_log.value, '$.fields."identity.user"'),
                      json_extract(event_log.value, '$.fields.identity.user')
                  ) AS TEXT) = :user
            )
            ORDER BY created_at DESC
            SQL;

        $items = [];
        $stmt = $this->db->query($sql, ['history_id' => $historyId, 'user' => $user]);
        while (false !== ($row = $stmt->fetch())) {
            $items[] = $this->getObject($row);
        }

        return $items;
    }

    /**
     * Will return the last event by reference.
     *
     * @param string|int $reference Reference to search by.
     * @param array $criteria Criteria to search by.
     * @param array $opts Query options.
     *
     * @return EntityItem|null The event or null if not found.
     */
    public function findByReference(string|int $reference, array $criteria = [], array $opts = []): ?EntityItem
    {
        $criteria[EntityTable::COLUMN_REFERENCE] = $reference;

        $items = (clone $this)
            ->setPerpage(1)
            ->setStart(0)
            ->setDescendingOrder()
            ->setSort(EntityTable::COLUMN_CREATED_AT)
            ->findAll($criteria, opts: $opts);

        return $items[0] ?? null;
    }

    /**
     * Will return the last event by reference.
     *
     * @param string|int $reference reference id to remove.
     * @param array $criteria Filter criteria. By default, it will only remove pending events.
     */
    public function removeByReference(string|int $reference, array $criteria = []): bool
    {
        if (empty($criteria)) {
            $criteria[EntityTable::COLUMN_STATUS] = EventStatus::PENDING->value;
        }

        $criteria[EntityTable::COLUMN_REFERENCE] = $reference;

        $stmt = $this->db->delete($this->table, $criteria, [
            'limit' => 1,
            'orderby' => [EntityTable::COLUMN_CREATED_AT => 'DESC'],
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array $criteria Criteria to search by.
     * @param array $cols Columns to select.
     * @return array<EntityItem> empty array if no match found.
     */
    public function findAll(array $criteria = [], array $cols = [], array $opts = []): array
    {
        return $this->_findAll($criteria, $cols, $opts);
    }

    public function save(EntityItem $object, array $opts = []): string
    {
        return $this->_save($object, useUUID: true, opts: $opts);
    }

    /**
     * Insert the envelope once. A replay must keep the existing status and attempts.
     */
    public function insertTransported(string $id, EntityItem $object, array $opts = []): EntityItem
    {
        $object->id = $id;
        $object->validate();

        $sql = <<<'SQL'
            INSERT INTO events (id, status, reference, event, event_data, options, attempts, logs, created_at, updated_at)
            VALUES (:id, :status, :reference, :event, :event_data, :options, :attempts, :logs, :created_at, :updated_at)
            ON CONFLICT(id) DO NOTHING
            SQL;

        if (1 === $this->db->query($sql, $object->getAll(transform: true), $opts)->rowCount()) {
            $object->updatePrimaryData();
            return $object;
        }

        return $this->findById($id) ?? throw new RuntimeException('The journal entry was removed during queue replay.');
    }

    /**
     * Publish progress committed in a per-user database. Keep the ID so transfer can be retried.
     *
     * @param array<EntityItem> $events
     */
    public function publishImportProgress(array $events): void
    {
        $opts = [Options::FAIL_FAST_ON_LOCK => true];
        $this->db->transactional(
            function () use ($events, $opts): void {
                foreach ($events as $event) {
                    assert(null !== $event->id && null !== $event->reference, 'Imported progress requires an ID and reference.');
                    if (null !== $this->findById($event->id)) {
                        continue;
                    }

                    $previous = $this->findByReference($event->reference, opts: $opts);
                    if (null !== $previous) {
                        if ($previous->created_at > $event->created_at) {
                            continue;
                        }
                        if (EventStatus::RUNNING !== $previous->status) {
                            $this->remove($previous, $opts);
                        }
                    }

                    $this->insertTransported($event->id, $event, $opts);
                }
            },
            options: $opts + ['immediate' => true],
        );
    }

    /**
     * @param array<EntityItem> $items
     *
     * @return array<string, EntityItem>
     */
    public function saveAll(array $items): array
    {
        return $this->_saveAll($items, useUUID: true);
    }

    public function remove(EntityItem|array $criteria, array $opts = []): bool
    {
        return $this->_remove($criteria, $opts);
    }

    public function countByStatus(EventStatus $status): int
    {
        return $this->db->getCount($this->table, [EntityTable::COLUMN_STATUS => $status->value]);
    }
}
