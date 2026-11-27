<?php
/**
 * Plugin Name: Nalichno Inventory for WooCommerce
 * Description: Local warehouse locations and inventory foundation, independent of shipping and cloud accounts.
 * Version: 1.1.0
 * Author: OctavaWMS
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.2
 * Text Domain: nalichno-inventory
 */

if (!defined('ABSPATH')) {
    exit;
}

// Also fail safely if PHP is downgraded after activation, before loading classes.
if (version_compare(PHP_VERSION, '8.1', '<')) {
    add_action('admin_notices', static function () {
        if ((get_current_screen()->base ?? '') === 'plugins' && current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Nalichno Inventory requires PHP 8.1 or newer.', 'nalichno-inventory') . '</p></div>';
        }
    });
    return;
}

// No Composer runtime dependency; the distributable includes this PSR-4 loader.
spl_autoload_register(static function ($class) {
    $prefix = 'OctavaWMS\\WooCommerceInventory\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_readable($file)) {
            require_once $file;
        }
    }
});

register_activation_hook(__FILE__, ['OctavaWMS\\WooCommerceInventory\\Plugin', 'activate']);
add_action('before_woocommerce_init', static function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});
add_action('init', static function () {
    \OctavaWMS\WooCommerceInventory\Plugin::boot();
});
