<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Replenishment;

use OctavaWMS\WooCommerceInventory\Storage\{Database, StorageException};

/** All writers acquire the product balance lock before changing these earmarks. */
final class Unallocated
{
    public static function outstanding(Database $db, int $product): int
    {
        $version = (int) get_option(ReplenishmentSchema::OPTION, 0);
        if ($version === 0) return \OctavaWMS\WooCommerceInventory\Purchasing\PurchaseSchema::pending($db, $product);
        if ($version !== ReplenishmentSchema::VERSION) throw new StorageException('transfer_setup_required');
        // Current locking read, never a snapshot from before the balance lock.
        $rows = $db->rows('SELECT quantity FROM `'.$db->table('transfer_unallocated').'` WHERE product_id=%d FOR UPDATE', [$product]);
        return (int) array_sum(array_column($rows, 'quantity')) + \OctavaWMS\WooCommerceInventory\Purchasing\PurchaseSchema::pending($db, $product);
    }
}
