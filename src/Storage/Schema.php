<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

final class Schema
{
    public const VERSION = 3;
    public const OPTION = 'nalichno_schema_version';
    public const TABLES = ['locations', 'balances', 'positions', 'reservations', 'movements', 'imports', 'commands', 'structure', 'location_events', 'enrollments', 'order_workflows', 'picks', 'return_lines'];

    public function __construct(private readonly Database $db)
    {
    }

    /** Version 1 is immutable. Later changes must be explicit additive migrations. */
    public function definitions(): array
    {
        return [
            'locations' => [
                'columns' => ['id', 'code', 'name', 'active', 'version', 'created_at', 'updated_at'],
                'unique' => [['id'], ['code']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    code varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    name varchar(160) NOT NULL DEFAULT '',
                    active tinyint unsigned NOT NULL DEFAULT 1,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (id), UNIQUE KEY code (code),
                    CHECK (active IN (0,1))",
            ],
            'balances' => [
                'columns' => ['product_id', 'physical', 'reserved', 'held', 'version', 'updated_at'],
                'unique' => [['product_id']],
                'sql' => "product_id bigint unsigned NOT NULL,
                    physical bigint unsigned NOT NULL DEFAULT 0,
                    reserved bigint unsigned NOT NULL DEFAULT 0,
                    held bigint unsigned NOT NULL DEFAULT 0,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (product_id),
                    CHECK (physical >= reserved + held)",
            ],
            'positions' => [
                'columns' => ['product_id', 'location_id', 'quantity', 'version'],
                'unique' => [['product_id', 'location_id']],
                // location_id=0 is unallocated; real bin IDs are positive.
                'sql' => "product_id bigint unsigned NOT NULL,
                    location_id bigint unsigned NOT NULL DEFAULT 0,
                    quantity bigint unsigned NOT NULL DEFAULT 0,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    PRIMARY KEY (product_id,location_id), KEY location_id (location_id)",
            ],
            'reservations' => [
                'columns' => ['order_id', 'order_item_id', 'product_id', 'quantity', 'version', 'updated_at'],
                'unique' => [['order_id', 'order_item_id']],
                'sql' => "order_id bigint unsigned NOT NULL,
                    order_item_id bigint unsigned NOT NULL,
                    product_id bigint unsigned NOT NULL,
                    quantity bigint unsigned NOT NULL DEFAULT 0,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (order_id,order_item_id), KEY product_id (product_id)",
            ],
            'movements' => [
                'columns' => ['id', 'command_key', 'product_id', 'actor_id', 'kind', 'reason', 'reference', 'details', 'created_at'],
                'unique' => [['id']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    command_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    product_id bigint unsigned NOT NULL,
                    actor_id bigint unsigned NOT NULL,
                    kind varchar(32) NOT NULL,
                    reason varchar(255) NOT NULL,
                    reference varchar(191) NOT NULL DEFAULT '',
                    details longtext NOT NULL,
                    created_at datetime NOT NULL,
                    PRIMARY KEY (id), KEY product_id (product_id), KEY command_key (command_key)",
            ],
            'imports' => [
                'columns' => ['id', 'source_hash', 'status', 'actor_id', 'review', 'created_at', 'updated_at'],
                'unique' => [['id'], ['source_hash']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    source_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    status varchar(32) NOT NULL DEFAULT 'preview',
                    actor_id bigint unsigned NOT NULL,
                    review longtext NOT NULL,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (id), UNIQUE KEY source_hash (source_hash)",
            ],
            'commands' => [
                'columns' => ['command_key', 'request_hash', 'actor_id', 'operation', 'result', 'created_at'],
                'unique' => [['command_key']],
                'sql' => "command_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    request_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    actor_id bigint unsigned NOT NULL,
                    operation varchar(64) NOT NULL,
                    result longtext NULL,
                    created_at datetime NOT NULL,
                    PRIMARY KEY (command_key)",
            ],
        ];
    }

    public function install(): void
    {
        $version = (string) $this->db->scalar('SELECT VERSION()');
        if (stripos($version, 'sqlite') !== false) {
            throw new StorageException('sqlite_unsupported');
        }
        $maria = stripos($version, 'MariaDB') !== false;
        $version = preg_replace('/^5\.5\.5-/', '', $version);
        preg_match('/^\d+\.\d+\.\d+/', $version, $match);
        if (version_compare($match[0] ?? '0', $maria ? '10.6' : '8.0.16', '<')) {
            throw new StorageException('database_version');
        }
        $lock = 'nalichno_schema_' . substr(hash('sha256', $this->db->prefix() . ':' . $this->db->scalar('SELECT DATABASE()')), 0, 40);
        if ((int) $this->db->scalar('SELECT GET_LOCK(%s, 5)', [$lock]) !== 1) {
            throw new StorageException('migration_busy');
        }
        try {
            foreach ($this->definitions() as $name => $definition) {
                $table = $this->db->table($name);
                if (strlen($table) > 64) {
                    throw new StorageException('invalid_table_prefix');
                }
                // DDL auto-commits. Repeating a partially completed migration is safe;
                // existing tables are verified, never silently rewritten or emptied.
                $this->db->execute("CREATE TABLE IF NOT EXISTS `$table` ({$definition['sql']}) ENGINE=InnoDB " . $this->db->charset());
            }
            $this->verifyDefinitions($this->definitions());
            \OctavaWMS\WooCommerceInventory\Workflow\WorkflowSchema::install($this->db);
            (new Hierarchy($this->db))->install();
            $this->verify();
        } finally {
            $this->db->scalar('SELECT RELEASE_LOCK(%s)', [$lock]);
        }
    }

    public function verify(): void
    {
        $this->verifyLayout();
        (new Hierarchy($this->db))->verify();
    }

    public function verifyLayout(): void
    {
        $definitions = $this->definitions() + Hierarchy::definitions() + \OctavaWMS\WooCommerceInventory\Workflow\WorkflowSchema::definitions();
        $definitions['locations']['columns'] = array_merge($definitions['locations']['columns'], ['kind', 'parent_id']);
        $definitions['locations']['sql'] .= "\n" . Hierarchy::COLUMNS;
        $this->verifyDefinitions($definitions);
    }

    public function verifyExtension(array $definitions): void
    {
        $this->verifyDefinitions($definitions);
    }

    private function verifyDefinitions(array $definitions): void
    {
        foreach ($definitions as $name => $definition) {
            $table = $this->db->table($name);
            $engine = $this->db->scalar(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', [$table]
            );
            if (strtolower((string) $engine) !== 'innodb') {
                throw new StorageException('schema_not_transactional');
            }
            $columns = array_column($this->db->rows("SHOW FULL COLUMNS FROM `$table`"), null, 'Field');
            if (array_diff($definition['columns'], array_keys($columns)) !== []) {
                throw new StorageException('schema_incomplete');
            }
            foreach ($definition['columns'] as $field) {
                preg_match('/(?:^|\n)\s*' . preg_quote($field, '/') . '\s+((?:bigint|tinyint)(?: unsigned)?|varchar\(\d+\)|char\(\d+\)|datetime|longtext)([^,\n]*)/', $definition['sql'], $expected);
                $actualType = preg_replace('/\b(bigint|tinyint)\(\d+\)/', '$1', strtolower($columns[$field]['Type']));
                $nullable = !str_contains($expected[2] ?? '', 'NOT NULL');
                if ($actualType !== ($expected[1] ?? '') || ($columns[$field]['Null'] === 'YES') !== $nullable
                    || (str_contains($expected[2] ?? '', 'AUTO_INCREMENT') && !str_contains($columns[$field]['Extra'], 'auto_increment'))
                    || (preg_match('/COLLATE (\w+)/', $expected[2] ?? '', $collation) && $columns[$field]['Collation'] !== $collation[1])) {
                    throw new StorageException('schema_column_mismatch');
                }
            }
            $indexes = [];
            foreach ($this->db->rows("SHOW INDEX FROM `$table`") as $index) {
                if ((int) $index['Non_unique'] === 0) {
                    $indexes[$index['Key_name']][(int) $index['Seq_in_index']] = $index['Sub_part'] === null ? $index['Column_name'] : null;
                }
            }
            $unique = [];
            foreach ($indexes as $parts) {
                ksort($parts);
                $unique[] = array_values($parts);
            }
            foreach ($definition['unique'] as $required) {
                if (!in_array($required, $unique, true)) {
                    throw new StorageException('schema_missing_unique_key');
                }
            }
            $checks = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_TYPE='CHECK'", [$table]
            );
            if ($checks < substr_count($definition['sql'], 'CHECK (')) {
                throw new StorageException('schema_missing_check');
            }
        }
    }
}
