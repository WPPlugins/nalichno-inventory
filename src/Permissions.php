<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory;

final class Permissions
{
    public const VIEW = 'nalichno_view_inventory';
    public const MANAGE = 'nalichno_manage_inventory';

    public static function install(): void
    {
        foreach (['administrator', 'shop_manager'] as $name) {
            $role = get_role($name);
            if ($role !== null) {
                $role->add_cap(self::VIEW);
                $role->add_cap(self::MANAGE);
            }
        }
    }
}
