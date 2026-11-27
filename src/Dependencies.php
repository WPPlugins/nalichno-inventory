<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory;

final class Dependencies
{
    public static function error(string $php, string $wordpress, ?string $woocommerce, bool $network): ?string
    {
        if ($network) {
            return 'network_activation';
        }
        if (version_compare($php, '8.1', '<')) {
            return 'php_version';
        }
        if (version_compare($wordpress, '6.5', '<')) {
            return 'wordpress_version';
        }
        if ($woocommerce === null || version_compare($woocommerce, '8.2', '<')) {
            return 'woocommerce_version';
        }
        return null;
    }

    public static function current(bool $network = false): ?string
    {
        return self::error(PHP_VERSION, (string) get_bloginfo('version'), defined('WC_VERSION') ? WC_VERSION : null, $network);
    }
}
