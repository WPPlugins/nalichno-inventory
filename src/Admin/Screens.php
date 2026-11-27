<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\Plugin;
use OctavaWMS\WooCommerceInventory\Storage\Commands;
use OctavaWMS\WooCommerceInventory\Storage\Database;
use OctavaWMS\WooCommerceInventory\Storage\Locations;
use OctavaWMS\WooCommerceInventory\Storage\Schema;
use OctavaWMS\WooCommerceInventory\Storage\StorageException;
use Throwable;

final class Screens
{
    public function __construct(private readonly Database $db)
    {
    }

    public function register(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_menu', [$this, 'menu']);
        add_filter('parent_file', [$this, 'parentMenu']);
        add_filter('submenu_file', [$this, 'selectedMenu']);
        add_action('wp_ajax_nalichno_purchase', [new PurchaseScreen($this->db), 'action']);
        add_action('admin_post_nalichno_transfer', [new ReplenishmentScreen($this->db), 'action']);
        add_action('admin_post_nalichno_location', [$this, 'locationAction']);
        add_action('admin_post_nalichno_upgrade', [$this, 'upgradeAction']);
        add_action('admin_post_nalichno_stock', [new InventoryScreen($this->db), 'action']);
        add_action('admin_post_nalichno_import', [new ImportScreen($this->db), 'action']);
    }

    public function assets(string $hook): void
    {
        if (!in_array($hook, ['toplevel_page_nalichno-inventory', 'woocommerce_page_nalichno-inventory'], true) || !current_user_can(Permissions::VIEW)) {
            return;
        }
        $tab = self::activeTab();
        if ($tab === 'locations') {
            wp_enqueue_style('nalichno-locations', plugins_url('locations.css', __FILE__), [], Plugin::VERSION);
        }
        if ($tab === 'orders') {
            WooScreens::enqueuePickingStyles();
        }
        if ($tab === 'purchases') {
            wp_enqueue_style('nalichno-purchases', plugins_url('purchases.css', __FILE__), [], substr(hash_file('sha256', __DIR__.'/purchases.css'),0,12));
            wp_enqueue_script('nalichno-purchases', plugins_url('purchases.js', __FILE__), [], substr(hash_file('sha256', __DIR__.'/purchases.js'),0,12),true);
            wp_localize_script('nalichno-purchases','nalichnoPurchaseText',[
                'remove'=>__('Remove','nalichno-inventory'), 'expected'=>__('Expected units','nalichno-inventory'),
                'bin'=>__('Scan or select a bin','nalichno-inventory'), 'quantity'=>__('Units','nalichno-inventory'),
                'select'=>__('Choose an exact product or bin before continuing.','nalichno-inventory'),
                'retry'=>__('Retry the same request','nalichno-inventory'),
                'pending'=>__('Unable to confirm the result. Retry this unchanged request before another operation.','nalichno-inventory'),
                'invalid'=>__('Check quantities and references before continuing.','nalichno-inventory'),
                'empty'=>__('No matching products. Try a name, SKU or ID.','nalichno-inventory'),
                'review'=>__('Review before posting','nalichno-inventory'), 'back'=>__('Back to editing','nalichno-inventory'),
                'confirm'=>__('Confirm action','nalichno-inventory'), 'saving'=>__('Saving…','nalichno-inventory')
            ]);
        }
        if ($tab === 'replenishment') {
            wp_enqueue_style('nalichno-replenishment', plugins_url('replenishment.css', __FILE__), [], substr(hash_file('sha256', __DIR__.'/replenishment.css'),0,12));
        }
        if ($tab === 'import') {
            wp_enqueue_style('nalichno-import-review', plugins_url('import-review.css', __FILE__), [], Plugin::VERSION . '-' . substr(hash_file('sha256', __DIR__ . '/import-review.css'), 0, 12));
        }
        if (in_array($tab, ['inventory', 'orders', 'external', 'replenishment'], true)) {
            wp_enqueue_style('nalichno-workbench', plugins_url('workbench.css', __FILE__), [], Plugin::VERSION . '-' . substr(hash_file('sha256', __DIR__ . '/workbench.css'), 0, 12));
            if ($tab === 'external') { wp_enqueue_style('nalichno-product-stock', plugins_url('product-stock.css', __FILE__), [], substr(hash_file('sha256', __DIR__ . '/product-stock.css'),0,12)); }
        }
    }

    public function menu(): void
    {
        add_menu_page(__('Nalichno Inventory', 'nalichno-inventory'), 'Налично.БГ', Permissions::VIEW, 'nalichno-inventory', [$this, 'render'], 'dashicons-archive', 56);
        foreach (self::tabs() as $tab => $label) {
            $slug = $tab === 'inventory' ? 'nalichno-inventory' : 'nalichno-inventory&tab=' . $tab;
            add_submenu_page('nalichno-inventory', $label, $label, Permissions::VIEW, $slug, [$this, 'render']);
        }
    }

    private static function tabs(): array
    {
        return [
            'inventory' => __('Inventory', 'nalichno-inventory'),
            'purchases' => __('Incoming stock', 'nalichno-inventory'),
            'orders' => __('Orders', 'nalichno-inventory'),
            'locations' => __('Locations', 'nalichno-inventory'),
            'external' => __('External warehouses', 'nalichno-inventory'),
            'replenishment' => __('Replenishment', 'nalichno-inventory'),
            'import' => __('Import', 'nalichno-inventory'),
            'settings' => __('Settings', 'nalichno-inventory'),
        ];
    }

    private static function activeTab(): string
    {
        $tab = sanitize_key(WorkbenchUi::value('tab'));
        return isset(self::tabs()[$tab]) ? $tab : 'inventory';
    }

    private static function isNalichnoPage(): bool
    {
        return WorkbenchUi::value('page') === 'nalichno-inventory';
    }

    public function parentMenu(string $parent): string
    {
        return self::isNalichnoPage() ? 'nalichno-inventory' : $parent;
    }

    public function selectedMenu(?string $submenu): ?string
    {
        if (!self::isNalichnoPage()) {
            return $submenu;
        }
        $tab = self::activeTab();
        return $tab === 'inventory' ? 'nalichno-inventory' : 'nalichno-inventory&tab=' . $tab;
    }

    public function render(): void
    {
        if (!current_user_can(Permissions::VIEW)) {
            wp_die(esc_html__('You do not have permission to view inventory.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        $tabs = self::tabs();
        $tab = self::activeTab();
        echo '<div class="wrap"><h1>' . esc_html('Налично.БГ') . '</h1><nav class="nav-tab-wrapper">';
        foreach ($tabs as $slug => $label) {
            echo '<a class="nav-tab' . ($slug === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(self::url($slug)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav><h2>' . esc_html($tabs[$tab]) . '</h2>';
        WorkflowScreen::notice();
        if (($notice = WorkbenchUi::value('notice')) !== '') {
            $message = self::message(sanitize_key($notice));
            echo '<div class="notice notice-info"><p>' . esc_html($message) . '</p></div>';
        }
        try {
            if ((int) get_option(Schema::OPTION, 0) !== Schema::VERSION) {
                throw new StorageException('schema_incomplete');
            }
            (new Schema($this->db))->verify();
            match ($tab) {
                'locations' => $this->locations(),
                'external' => (new ExternalScreen($this->db))->render(),
                'purchases' => (new PurchaseScreen($this->db))->render(),
                'replenishment' => (new ReplenishmentScreen($this->db))->render(),
                'settings' => $this->settings(),
                'orders' => $this->orders(),
                'import' => $this->imports(),
                default => $this->inventory(),
            };
        } catch (Throwable $error) {
            echo '<p>' . esc_html__('Local storage is unavailable. No inventory changes have been made. Ask an administrator to check setup.', 'nalichno-inventory') . '</p>';
            if (current_user_can('manage_options')) {
                $this->upgradeForm();
            }
        }
        echo '</div>';
    }

    private function inventory(): void
    {
        (new InventoryScreen($this->db))->render();
    }

    private function orders(): void
    {
        (new WooScreens($this->db))->orders();
        $id = WorkbenchUi::id('order_id');
        if ($id && ($order = wc_get_order($id))) {
            (new WorkflowScreen($this->db))->order($order);
        }
    }

    private function imports(): void
    {
        (new ImportScreen($this->db))->render();
    }

    private function settings(): void
    {
        echo '<h3>' . esc_html__('Local storage', 'nalichno-inventory') . '</h3><p>' . esc_html__('Inventory belongs to this WordPress site. No cloud connection, shipping plugin or account is required.', 'nalichno-inventory') . '</p>';
        echo '<h3>' . esc_html__('Optional Octava account', 'nalichno-inventory') . '</h3><p>' . esc_html__('Not connected. Native account connection is a later milestone; existing shipping credentials are not read or copied.', 'nalichno-inventory') . '</p>';
        (new WorkflowScreen($this->db))->settings();
        echo '<h3>' . esc_html__('Data retention', 'nalichno-inventory') . '</h3><p>' . esc_html__('Deactivating or deleting the plugin retains warehouse data and history in this site database. Include these tables in your WordPress backups.', 'nalichno-inventory') . '</p>';
    }

    private function locations(): void
    {
        (new LocationScreen($this->db))->render();
    }

    public function locationAction(): void
    {
        if (!Request::isPost() || !current_user_can(Permissions::MANAGE)) {
            wp_die(esc_html__('You do not have permission to change inventory.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        check_admin_referer('nalichno_location');
        $notice = 'saved';
        try {
            if ((int) get_option(Schema::OPTION, 0) !== Schema::VERSION) {
                throw new StorageException('schema_incomplete');
            }
            (new Schema($this->db))->verify();
            $locations = new Locations($this->db, new Commands($this->db));
            $operation = Request::post('operation');
            $key = Request::post('key');
            $actor = (int) get_current_user_id();
            if ($operation === 'basic') {
                $locations->createBasic($key, $actor);
            } elseif ($operation === 'create') {
                $locations->createNode(Request::post('code'), Request::post('name'), Request::post('kind'), Request::post('parent_id') === '' ? null : (int) Request::post('parent_id'), $key, $actor);
            } elseif ($operation === 'update') {
                $locations->update((int) Request::post('id'), (int) Request::post('version'), Request::post('code'), Request::post('name'), Request::post('parent_id') === '' ? null : (int) Request::post('parent_id'), $key, $actor);
            } elseif ($operation === 'active' && in_array(Request::post('active'), ['0', '1'], true)) {
                $locations->setActive((int) Request::post('id'), (int) Request::post('version'), Request::post('active') === '1', $key, $actor);
            } else {
                throw new StorageException('invalid_location');
            }
        } catch (StorageException $error) {
            $notice = in_array($error->getMessage(), ['location_exists', 'invalid_location', 'stale_location', 'location_not_empty', 'command_conflict', 'invalid_parent', 'room_limit', 'bin_limit', 'room_has_children', 'ambiguous_room'], true) ? $error->getMessage() : 'storage_error';
        } catch (Throwable $error) {
            $notice = 'storage_error';
        }
        wp_safe_redirect(add_query_arg('notice', $notice, self::url('locations')));
        exit;
    }

    public function upgradeAction(): void
    {
        if (!Request::isPost() || !current_user_can('manage_options')) {
            wp_die(esc_html__('Only an administrator can prepare local storage.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        check_admin_referer('nalichno_upgrade');
        try {
            Plugin::activate(false);
        } catch (Throwable $error) {
            wp_die(esc_html__('Local storage could not be prepared. Check the database requirements and retry. Existing data has been preserved.', 'nalichno-inventory'));
        }
        wp_safe_redirect(self::url('settings'));
        exit;
    }

    private function upgradeForm(): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="nalichno_upgrade">';
        wp_nonce_field('nalichno_upgrade');
        submit_button(__('Prepare local storage', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</form><p>' . esc_html__('Requires MySQL 8.0.16+ or MariaDB 10.6+ with InnoDB. This does not change product stock.', 'nalichno-inventory') . '</p>';
    }

    private static function url(string $tab): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => $tab], admin_url('admin.php'));
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'invalid_parent' => __('Bins must belong directly to an active room. Rooms cannot have a parent.', 'nalichno-inventory'),
            'room_limit' => __('This plan allows one active room. Existing rooms and stock are preserved.', 'nalichno-inventory'),
            'bin_limit' => __('The configured active-bin limit has been reached. Existing stock remains available.', 'nalichno-inventory'),
            'room_has_children' => __('Archive the empty child bins before archiving their room.', 'nalichno-inventory'),
            'ambiguous_room' => __('Select one active room before creating bins.', 'nalichno-inventory'),
            'saved' => __('Location saved.', 'nalichno-inventory'),
            'location_exists' => __('That location code already exists, including archived locations.', 'nalichno-inventory'),
            'invalid_location' => __('Enter a valid location code and name within the displayed limits.', 'nalichno-inventory'),
            'stale_location' => __('This location changed. Reload the page and review it before retrying.', 'nalichno-inventory'),
            'location_not_empty' => __('Move all stock out of this location before archiving it.', 'nalichno-inventory'),
            'command_conflict' => __('This request was already used with different details. Reload and review the location.', 'nalichno-inventory'),
            default => __('The operation could not be confirmed. Reload locations to check the result before retrying.', 'nalichno-inventory'),
        };
    }
}
