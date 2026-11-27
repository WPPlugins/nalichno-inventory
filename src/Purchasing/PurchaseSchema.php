<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Purchasing;

use OctavaWMS\WooCommerceInventory\Storage\{Database,Schema,StorageException};

/** Explicit, additive, site-local storage. Never initialized by reading a screen. */
final class PurchaseSchema
{
    public const OPTION='nalichno_purchase_schema_version';
    public const VERSION=1;
    public const TABLES=['purchase_orders','purchase_events','purchase_unallocated'];
    public function __construct(private readonly Database $db) {}
    public static function definitions():array
    {
        return [
            'purchase_orders'=>[
                'columns'=>['id','type','state','supplier','reference','expected_date','notes','items','actor_id','version','created_at','updated_at'],
                'unique'=>[['id']],
                'sql'=>"id bigint unsigned NOT NULL AUTO_INCREMENT,
                    type varchar(16) NOT NULL,
                    state varchar(24) NOT NULL DEFAULT 'draft',
                    supplier varchar(160) NOT NULL DEFAULT '',
                    reference varchar(191) NOT NULL DEFAULT '',
                    expected_date varchar(10) NOT NULL DEFAULT '',
                    notes longtext NOT NULL,
                    items longtext NOT NULL,
                    actor_id bigint unsigned NOT NULL,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY(id),
                    KEY state(state),
                    KEY created_at(created_at)"
            ],
            'purchase_events'=>[
                'columns'=>['id','order_id','command_key','operation','reference','actor_id','details','created_at'],
                'unique'=>[['id'],['order_id','reference']],
                'sql'=>"id bigint unsigned NOT NULL AUTO_INCREMENT,
                    order_id bigint unsigned NOT NULL,
                    command_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    operation varchar(24) NOT NULL,
                    reference varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    actor_id bigint unsigned NOT NULL,
                    details longtext NOT NULL,
                    created_at datetime NOT NULL,
                    PRIMARY KEY(id),
                    UNIQUE KEY receipt(order_id,
                    reference)"
            ],
            'purchase_unallocated'=>[
                'columns'=>['order_id','product_id','quantity'],'unique'=>[['order_id','product_id']],
                'sql'=>"order_id bigint unsigned NOT NULL,
                    product_id bigint unsigned NOT NULL,
                    quantity bigint unsigned NOT NULL,
                    PRIMARY KEY(order_id,
                    product_id),
                    KEY product_id(product_id)"
            ]
        ];
    }
    public function verify():void {(new Schema($this->db))->verifyExtension(self::definitions());}
    public function install():void
    {
        $v=(int)get_option(self::OPTION,0);if($v>self::VERSION)throw new StorageException('newer_purchase_schema');
        (new Schema($this->db))->verify();if($v===self::VERSION){$this->verify();return;}
        $lock='nalichno_purchase_'.substr(hash('sha256',$this->db->prefix().':'.$this->db->scalar('SELECT DATABASE()')),0,40);
        if((int)$this->db->scalar('SELECT GET_LOCK(%s,5)',[$lock])!==1)throw new StorageException('migration_busy');
        try{
            foreach(self::definitions()as$name=>$d){$t=$this->db->table($name);if(strlen($t)>64)throw new StorageException('invalid_table_prefix');$this->db->execute("CREATE TABLE IF NOT EXISTS `$t` ({$d['sql']}) ENGINE=InnoDB ".$this->db->charset());}
            $this->verify();update_option(self::OPTION,self::VERSION,false);if((int)get_option(self::OPTION)!==self::VERSION)throw new StorageException('schema_version_not_saved');
        }finally{$this->db->scalar('SELECT RELEASE_LOCK(%s)',[$lock]);}
    }
    /** Call only after the product balance lock for writers. Missing installed storage fails closed. */
    public static function pending(Database $db,int $product):int
    {
        $v=(int)get_option(self::OPTION,0);if($v===0)return 0;if($v!==self::VERSION)throw new StorageException('purchase_setup_required');
        return (int)array_sum(array_column($db->rows('SELECT quantity FROM `'.$db->table('purchase_unallocated').'` WHERE product_id=%d FOR UPDATE',[$product]),'quantity'));
    }
}
