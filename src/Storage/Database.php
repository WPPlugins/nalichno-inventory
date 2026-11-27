<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

final class Database
{
    public function __construct(private readonly object $wpdb)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $wpdb->prefix)) {
            throw new StorageException('invalid_table_prefix');
        }
    }

    public function table(string $name): string
    {
        if (!in_array($name, array_merge(Schema::TABLES, \OctavaWMS\WooCommerceInventory\Purchasing\PurchaseSchema::TABLES, \OctavaWMS\WooCommerceInventory\External\ExternalSchema::TABLES, \OctavaWMS\WooCommerceInventory\Replenishment\ReplenishmentSchema::TABLES), true)) {
            throw new StorageException('invalid_table');
        }
        return $this->wpdb->prefix . 'nalichno_' . $name;
    }

    public function prefix(): string
    {
        return $this->wpdb->prefix;
    }

    public function charset(): string
    {
        return $this->wpdb->get_charset_collate();
    }

    /** SQL templates come from plugin code. All request and stored data values use placeholders. */
    public function prepare(string $sql, array $values): string
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by wpdb; statements with no values contain only trusted SQL and allowlisted identifiers.
        return $values === [] ? $sql : $this->wpdb->prepare($sql, ...$values);
    }

    public function execute(string $sql, array $values = []): int
    {
        $old = $this->wpdb->suppress_errors(true);
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepare() binds all supplied values.
            $result = $this->wpdb->query($this->prepare($sql, $values));
            if ($result === false) {
                throw new StorageException('database_write_failed', $this->snapshotConflict());
            }
            return (int) $result;
        } finally {
            $this->wpdb->suppress_errors($old);
        }
    }

    public function rows(string $sql, array $values = []): array
    {
        $old = $this->wpdb->suppress_errors(true);
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepare() binds all supplied values.
            $rows = $this->wpdb->get_results($this->prepare($sql, $values), ARRAY_A);
            if ($this->wpdb->last_error !== '' || !is_array($rows)) {
                throw new StorageException('database_read_failed', $this->snapshotConflict());
            }
            return $rows;
        } finally {
            $this->wpdb->suppress_errors($old);
        }
    }

    private function snapshotConflict(): int
    {
        // MariaDB snapshot isolation reports ER_CHECKREAD (1020). Keep raw SQL
        // and driver text private; only this known serialization failure retries.
        return str_starts_with((string)$this->wpdb->last_error, 'Record has changed since last read') ? 1020 : 0;
    }

    public function scalar(string $sql, array $values = []): mixed
    {
        $rows = $this->rows($sql, $values);
        return $rows === [] ? null : reset($rows[0]);
    }
}
