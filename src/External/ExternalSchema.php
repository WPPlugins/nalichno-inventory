<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\External;

use OctavaWMS\WooCommerceInventory\Storage\{Database, Schema, StorageException};

/** Independent additive extension. Core schema 3 and its stock authority stay usable. */
final class ExternalSchema
{
    public const VERSION = 1;
    public const OPTION = 'nalichno_external_schema_version';
    public const TABLES = ['external_warehouses', 'external_balances', 'external_movements'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function definitions(): array
    {
        return [
            'external_warehouses' => [
                'columns' => ['id','code','name','kind','active','public_enabled','lead_min','lead_max','version','created_at','updated_at'],
                'unique' => [['id'],['code']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    code varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    name varchar(160) NOT NULL,
                    kind varchar(16) NOT NULL DEFAULT 'external',
                    active tinyint unsigned NOT NULL DEFAULT 1,
                    public_enabled tinyint unsigned NOT NULL DEFAULT 0,
                    lead_min bigint unsigned NOT NULL,
                    lead_max bigint unsigned NOT NULL,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (id), UNIQUE KEY code (code),
                    CHECK (kind='external'), CHECK (active IN (0,1)), CHECK (public_enabled IN (0,1)),
                    CHECK (lead_min>=1 AND lead_max>=lead_min AND lead_max<=365)",
            ],
            'external_balances' => [
                'columns' => ['warehouse_id','product_id','quantity','version','identity','updated_at'],
                'unique' => [['warehouse_id','product_id']],
                'sql' => "warehouse_id bigint unsigned NOT NULL,
                    product_id bigint unsigned NOT NULL,
                    quantity bigint unsigned NOT NULL DEFAULT 0,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    identity char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (warehouse_id,product_id), KEY product_id (product_id),
                    CHECK (quantity<=1000000000)",
            ],
            'external_movements' => [
                'columns' => ['id','command_key','warehouse_id','product_id','actor_id','kind','quantity','before_quantity','after_quantity','reason','reference','details','created_at'],
                'unique' => [['id']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    command_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    warehouse_id bigint unsigned NOT NULL,
                    product_id bigint unsigned NOT NULL DEFAULT 0,
                    actor_id bigint unsigned NOT NULL,
                    kind varchar(32) NOT NULL,
                    quantity bigint unsigned NOT NULL DEFAULT 0,
                    before_quantity bigint unsigned NOT NULL DEFAULT 0,
                    after_quantity bigint unsigned NOT NULL DEFAULT 0,
                    reason varchar(255) NOT NULL,
                    reference varchar(191) NOT NULL DEFAULT '',
                    details longtext NOT NULL,
                    created_at datetime NOT NULL,
                    PRIMARY KEY (id), KEY item (warehouse_id,product_id), KEY command_key (command_key)",
            ],
        ];
    }

    public function install(): void
    {
        if ((int) get_option(self::OPTION, 0) > self::VERSION) {
            throw new StorageException('newer_external_schema');
        }
        (new Schema($this->db))->verify();
        $lock = 'nalichno_external_' . substr(hash('sha256', $this->db->prefix() . ':' . $this->db->scalar('SELECT DATABASE()')), 0, 40);
        if ((int) $this->db->scalar('SELECT GET_LOCK(%s,5)', [$lock]) !== 1) {
            throw new StorageException('migration_busy');
        }
        try {
            foreach (self::definitions() as $name => $definition) {
                $table = $this->db->table($name);
                if (strlen($table)>64) {
                    throw new StorageException('invalid_table_prefix');
                }
                $this->db->execute("CREATE TABLE IF NOT EXISTS `$table` ({$definition['sql']}) ENGINE=InnoDB " . $this->db->charset());
            }
            $this->verify();
            update_option(self::OPTION, self::VERSION, false);
            if ((int) get_option(self::OPTION)!==self::VERSION) {
                throw new StorageException('external_schema_not_saved');
            }
        } finally {
            $this->db->scalar('SELECT RELEASE_LOCK(%s)', [$lock]);
        }
    }

    public function verify(): void
    {
        (new Schema($this->db))->verifyExtension(self::definitions());
    }

    public static function configured(): bool
    {
        return (int) get_option(self::OPTION, 0) === self::VERSION;
    }
}
