<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Workflow;

use OctavaWMS\WooCommerceInventory\Storage\{Database, Schema};

/** Version 3 adds opt-in workflow tables; existing inventory/receipts are untouched. */
final class WorkflowSchema
{
    public static function definitions(): array
    {
        return [
            'enrollments' => ['columns' => ['product_id', 'enabled', 'version', 'baseline', 'created_at', 'updated_at'], 'unique' => [['product_id']],
                'sql' => "product_id bigint unsigned NOT NULL,
                    enabled tinyint unsigned NOT NULL DEFAULT 0,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    baseline longtext NOT NULL,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (product_id), CHECK (enabled IN (0,1))"],
            'order_workflows' => ['columns' => ['order_id', 'version', 'state', 'demand', 'dispatch', 'updated_at'], 'unique' => [['order_id']],
                'sql' => "order_id bigint unsigned NOT NULL,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    state varchar(32) NOT NULL DEFAULT 'released',
                    demand longtext NOT NULL,
                    dispatch longtext NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (order_id)"],
            'picks' => ['columns' => ['order_id', 'order_item_id', 'product_id', 'location_id', 'quantity'], 'unique' => [['order_id', 'order_item_id', 'location_id']],
                'sql' => "order_id bigint unsigned NOT NULL,
                    order_item_id bigint unsigned NOT NULL,
                    product_id bigint unsigned NOT NULL,
                    location_id bigint unsigned NOT NULL,
                    quantity bigint unsigned NOT NULL,
                    PRIMARY KEY (order_id,order_item_id,location_id), KEY product_bin (product_id,location_id)"],
            'return_lines' => ['columns' => ['order_id', 'order_item_id', 'quantity', 'version', 'updated_at'], 'unique' => [['order_id', 'order_item_id']],
                'sql' => "order_id bigint unsigned NOT NULL,
                    order_item_id bigint unsigned NOT NULL,
                    quantity bigint unsigned NOT NULL DEFAULT 0,
                    version bigint unsigned NOT NULL DEFAULT 1,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (order_id,order_item_id)"],
        ];
    }

    public static function install(Database $db): void
    {
        foreach (self::definitions() as $name => $definition) {
            $table = $db->table($name);
            $db->execute("CREATE TABLE IF NOT EXISTS `$table` ({$definition['sql']}) ENGINE=InnoDB " . $db->charset());
        }
        (new Schema($db))->verifyExtension(self::definitions());
    }
}
