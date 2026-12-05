<?php

declare(strict_types=1);

namespace App\Libs\Database;

use App\Libs\Entity\StateInterface as iState;
use Closure;
use DateTimeInterface as iDate;
use Generator;
use PDOException;
use Psr\Log\LoggerInterface as iLogger;
use Psr\SimpleCache\CacheInterface as iCache;

interface DatabaseInterface
{
    /**
     * Create new instance.
     * @param iLogger|null $logger Logger to use, if null use default.
     * @param DBLayer|null $db Database layer to use, if null use default.
     * @param array|null $options PDO options.
     *
     * @return self Return new instance.
     */
    public function with(?iLogger $logger = null, ?DBLayer $db = null, ?array $options = null): self;

    /**
     * Set options
     *
     * @param array $options PDO options
     *
     * @return self return new instance with options.
     */
    public function withOptions(array $options): self;

    /**
     * Set options
     *
     * @param array $options PDO options
     *
     * @return self
     */
    public function setOptions(array $options): self;

    /**
     * Insert entity immediately.
     *
     * @param iState $entity Entity to insert
     *
     * @return iState Return given entity with valid primary key.
     */
    public function insert(iState $entity, array $opts = []): iState;

    /**
     * Find duplicate entities.
     *
     * @param iState $entity Entity to find duplicates for.
     * @param iCache $cache Cache to use for lookups.
     *
     * @return array<iState> Return array of duplicate entities.
     */
    public function duplicates(iState $entity, iCache $cache): array;

    /**
     * Get entity.
     *
     * @param iState $entity Item encoded in entity class to get.
     *
     * @return iState|null Return null if not found.
     */
    public function get(iState $entity): ?iState;

    /**
     * Load known state rows for an import batch.
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public function getRowsById(array $ids): array;

    /**
     * Load entities from database.
     *
     * @param iDate|null $date Get Entities That has changed since given time, if null get all.
     * @param array{fields?:array<string>,DATE_COLUMN?:string,class?:iState|null} $opts (Optional) options.
     *
     * @return array<iState>
     */
    public function getAll(?iDate $date = null, array $opts = []): array;

    /**
     * Return database records for given items.
     *
     * @param array<iState> $items Items to find.
     *
     * @return array<iState>
     */
    public function find(iState ...$items): array;

    /**
     * Find database item using backend name and id.
     *
     * @param string $backend Backend name.
     * @param int|string $id Backend id.
     * @param string|null $type (Optional) Type of item will speed up lookups.
     *
     * @return iState|null Return null if not found.
     */
    public function findByBackendId(string $backend, int|string $id, ?string $type = null): ?iState;

    /**
     * Update entity immediately.
     *
     * @param iState $entity Entity to update.
     *
     * @return iState Return the updated entity.
     */
    public function update(iState $entity, array $opts = []): iState;

    /**
     * Remove entity.
     *
     * @param iState $entity Entity to remove.
     *
     * @return bool Return true if removed, false if not found.
     */
    public function remove(iState $entity): bool;

    /**
     * Insert or update entities.
     *
     * @param array<iState> $entities Entities to commit.
     * @param array $opts (Optional) options.
     *
     * @return array{added: int, updated: int, failed: int} Return array with count for each operation.
     */
    public function commit(array $entities, array $opts = []): array;

    /**
     * Reset database to initial state.
     *
     * @return bool
     */
    public function reset(): bool;

    /**
     * Inject Logger.
     *
     * @param iLogger $logger
     *
     * @return $this
     */
    public function setLogger(iLogger $logger): self;

    /**
     * Get DBLayer instance.
     *
     * @return DBLayer
     */
    public function getDBLayer(): DBLayer;

    /**
     * Wrap queries into single transaction.
     *
     * @param Closure(DatabaseInterface): mixed $callback
     * @param array $options Transaction options.
     *
     * @return mixed Return value from callback.
     *
     * @throws PDOException if transaction fails.
     */
    public function transactional(Closure $callback, array $options = []): mixed;

    /**
     * Fetch data from database.
     *
     * @param array{fields?:array<string>,after?:DateTimeInterface|int|null,DATE_COLUMN?:string,class?:iState|null} $opts (Options to pass to the query)
     *   Supported options:
     *     - fields: array<string> Columns to select.
     *     - after: DateTimeInterface|int|null Only rows updated after this timestamp.
     *     - class: iState|null Override entity class.
     *
     * @return Generator<iState> Yielding each row of data.
     */
    public function fetch(array $opts = []): Generator;

    /**
     * Get total number of items in database.
     *
     * @param array $opts (Options to pass to the query)
     *
     * @return int Total number of items.
     */
    public function getTotal(array $opts = []): int;
}
