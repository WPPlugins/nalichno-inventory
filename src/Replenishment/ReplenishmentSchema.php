<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Replenishment;

use OctavaWMS\WooCommerceInventory\External\ExternalSchema;
use OctavaWMS\WooCommerceInventory\Storage\{Database, Schema, StorageException};

/** Explicit additive setup; ordinary reads never install storage or post quantities. */
final class ReplenishmentSchema
{
    public const OPTION = 'nalichno_replenishment_schema_version';
    public const VERSION = 1;
    public const TABLES = ['transfers', 'transfer_events', 'transfer_unallocated'];

    public function __construct(private readonly Database $db) {}

    public static function definitions(): array
    {
        return [
            'transfers' => [
                'columns' => ['id','warehouse_id','state','items','reference','actor_id','version','departed_at','created_at','updated_at'],
                'unique' => [['id']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    warehouse_id bigint unsigned NOT NULL,
                    state varchar(32) NOT NULL DEFAULT 'draft',
                    items longtext NOT NULL,
                    reference varchar(191) NOT NULL,
                    actor_id bigint unsigned NOT NULL,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    departed_at datetime NULL,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (id), KEY warehouse_id (warehouse_id), KEY state (state)",
            ],
            'transfer_unallocated' => [
                'columns' => ['transfer_id','product_id','quantity'],
                'unique' => [['transfer_id','product_id']],
                'sql' => "transfer_id bigint unsigned NOT NULL,
                    product_id bigint unsigned NOT NULL,
                    quantity bigint unsigned NOT NULL,
                    PRIMARY KEY (transfer_id,product_id), KEY product_id (product_id)",
            ],
            'transfer_events' => [
                'columns' => ['id','transfer_id','command_key','reference','operation','actor_id','details','created_at'],
                'unique' => [['id'],['transfer_id','reference']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    transfer_id bigint unsigned NOT NULL,
                    command_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    reference varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    operation varchar(32) NOT NULL,
                    actor_id bigint unsigned NOT NULL,
                    details longtext NOT NULL,
                    created_at datetime NOT NULL,
                    PRIMARY KEY (id), UNIQUE KEY receipt (transfer_id,reference)",
            ],
        ];
    }

    public function install(): void
    {
        if ((int)get_option(self::OPTION, 0)>self::VERSION) throw new StorageException('newer_replenishment_schema');
        (new Schema($this->db))->verify();
        (new ExternalSchema($this->db))->verify();
        // A missing table in an installed extension may mean lost stock evidence.
        // Never silently replace it with an empty ledger or empty earmarks.
        if ((int)get_option(self::OPTION, 0) === self::VERSION) {
            $this->verify();
            return;
        }
        $lock='nalichno_transfer_'.substr(hash('sha256',$this->db->prefix().':'.$this->db->scalar('SELECT DATABASE()')),0,40);
        if ((int)$this->db->scalar('SELECT GET_LOCK(%s,5)',[$lock])!==1) throw new StorageException('migration_busy');
        try {
            foreach(self::definitions() as $name=>$d) {
                $table=$this->db->table($name);
                if(strlen($table)>64) throw new StorageException('invalid_table_prefix');
                $this->db->execute("CREATE TABLE IF NOT EXISTS `$table` ({$d['sql']}) ENGINE=InnoDB ".$this->db->charset());
            }
            $this->verify();update_option(self::OPTION,self::VERSION,false);
            if((int)get_option(self::OPTION)!==self::VERSION)throw new StorageException('schema_version_not_saved');
        } finally {$this->db->scalar('SELECT RELEASE_LOCK(%s)',[$lock]);}
    }

    public function verify():void {(new Schema($this->db))->verifyExtension(self::definitions());}
}
