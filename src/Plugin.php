<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory;

use OctavaWMS\WooCommerceInventory\Admin\Screens;
use OctavaWMS\WooCommerceInventory\Storage\Database;
use OctavaWMS\WooCommerceInventory\Storage\Schema;
use OctavaWMS\WooCommerceInventory\Storage\StorageException;
use Throwable;

final class Plugin
{
    public const VERSION = '1.1.0';

    public static function activate(bool $networkWide = false): void
    {
        if (Dependencies::current($networkWide) !== null) {
            wp_die(esc_html__('Nalichno requires PHP 8.1+, WordPress 6.5+, WooCommerce 8.2+, and activation for an individual site.', 'nalichno-inventory'));
        }
        try {
            self::install();
        } catch (Throwable $error) {
            if ($error instanceof StorageException && $error->getMessage() === 'sqlite_unsupported') {
                wp_die(esc_html__('Nalichno requires MySQL 8.0.16+ or MariaDB 10.6+ with InnoDB. SQLite, including the default WordPress Playground database, is unsupported.', 'nalichno-inventory'));
            }
            wp_die(esc_html__('Local storage could not be prepared. Check the database requirements and retry. Existing data has been preserved.', 'nalichno-inventory'));
        }
    }

    public static function install(): void
    {
        global $wpdb;
        // Do not open newer schemas with older plugin code.
        if ((int) get_option(Schema::OPTION, 0) > Schema::VERSION) {
            throw new \RuntimeException('newer_schema');
        }
        (new Schema(new Database($wpdb)))->install();
        (new \OctavaWMS\WooCommerceInventory\External\ExternalSchema(new Database($wpdb)))->install();
        Permissions::install();
        update_option(Schema::OPTION, Schema::VERSION, false);
        if ((int) get_option(Schema::OPTION, 0) !== Schema::VERSION) {
            throw new \RuntimeException('schema_version_not_saved');
        }
    }

    public static function boot(): void
    {
        (new InstallationReporting())->register();
        if (Dependencies::current() !== null) {
            add_action('admin_notices', static function (): void {
                if (get_current_screen()?->base === 'plugins' && current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Nalichno requires PHP 8.1+, WordPress 6.5+, WooCommerce 8.2+, and activation for an individual site.', 'nalichno-inventory') . '</p></div>';
                }
            });
            return;
        }
        global $wpdb;
        (new \OctavaWMS\WooCommerceInventory\Workflow\Bridge(new Database($wpdb)))->register();
        (new \OctavaWMS\WooCommerceInventory\External\StorefrontAvailability(new Database($wpdb)))->register();
        if (is_admin()) {
            (new Screens(new Database($wpdb)))->register();
            (new \OctavaWMS\WooCommerceInventory\Admin\WooScreens(new Database($wpdb)))->register();
            (new \OctavaWMS\WooCommerceInventory\Admin\ProductStockPanel(new Database($wpdb)))->register();
            add_action('admin_post_nalichno_external', [new \OctavaWMS\WooCommerceInventory\Admin\ExternalScreen(new Database($wpdb)), 'action']);
            (new \OctavaWMS\WooCommerceInventory\Admin\WorkflowScreen(new Database($wpdb)))->register();
        }
        // Enrollment is empty by default. Views never enroll or activate stock management.
    }
}
