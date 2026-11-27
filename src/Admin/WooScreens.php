<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions, Plugin};
use OctavaWMS\WooCommerceInventory\Storage\{Database, Schema};
use OctavaWMS\WooCommerceInventory\Warehouse\{Availability, PickingList};
use Throwable;

final class WooScreens
{
    private readonly Availability $availability;

    public function __construct(private readonly Database $db)
    {
        $this->availability = new Availability($db);
    }

    public function register(): void
    {
        add_filter('manage_edit-product_columns', [$this, 'columns']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('manage_product_posts_custom_column', [$this, 'column'], 10, 2);
        add_action('add_meta_boxes', [$this, 'boxes']);
        add_action('woocommerce_product_after_variable_attributes', [$this, 'variation'], 10, 3);
        add_action('wp_ajax_nalichno_product_allocation', [new ProductAllocationBlock($this->db), 'action']);
        add_action('admin_post_nalichno_picking', [$this, 'printPicking']);
    }

    private function ready(): bool
    {
        return current_user_can(Permissions::VIEW) && (int) get_option(Schema::OPTION) === Schema::VERSION;
    }

    public static function allocationUrl(int $id): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => 'inventory', 'product_id' => $id], admin_url('admin.php'));
    }

    public function columns(array $columns): array
    {
        if ($this->ready()) {
            // Keep third-party columns in their original order; only position ours.
            unset($columns['nalichno_inventory']);
            $anchor = isset($columns['is_in_stock']) ? 'is_in_stock' : (isset($columns['name']) ? 'name' : null);
            $result = [];
            foreach ($columns as $key => $label) {
                $result[$key] = $label;
                if ($key === $anchor) {
                    $result['nalichno_inventory'] = __('Warehouse', 'nalichno-inventory');
                }
            }
            if ($anchor === null) {
                $result['nalichno_inventory'] = __('Warehouse', 'nalichno-inventory');
            }
            return $result;
        }
        return $columns;
    }

    public function column(string $column, int $id): void
    {
        if ($column === 'nalichno_inventory' && $this->ready()) {
            $this->listSummary($id);
        }
    }

    /** Product lists stay compact; full bins remain in product/allocation views. */
    private function listSummary(int $id): void
    {
        echo '<div class="nalichno-product-list-summary">';
        try {
            $product = wc_get_product($id);
            if ($product && $product->is_type('variable')) {
                echo '<span>' . esc_html__('Choose an exact variation.', 'nalichno-inventory') . '</span>';
                $url = get_edit_post_link($id, 'raw');
            } else {
                $stock = $this->availability->product($id);
                if ($stock === null) {
                    echo '<span>' . esc_html__('No local opening stock recorded.', 'nalichno-inventory') . '</span>';
                } else {
                    $sellable = (new \OctavaWMS\WooCommerceInventory\Workflow\Projection($this->db))->quantity($id);
                    echo '<strong>' . esc_html__('Physical units', 'nalichno-inventory') . ': ' . (int) $stock['physical'] . '</strong>';
                    echo '<span>' . esc_html__('Local sellable', 'nalichno-inventory') . ': ' . esc_html((string) $sellable) . ' · ' . esc_html__('Reserved', 'nalichno-inventory') . ': ' . (int) $stock['reserved'] . '</span>';
                    if ($stock['held'] > 0) {
                        echo '<span>' . esc_html__('Unavailable', 'nalichno-inventory') . ': ' . (int) $stock['held'] . '</span>';
                    }
                    if (!$stock['consistent']) {
                        echo '<span>' . esc_html__('Warehouse totals need reconciliation.', 'nalichno-inventory') . '</span>';
                    }
                }
                $url = self::allocationUrl($id);
            }
            if ($url) {
                echo '<a href="' . esc_url($url) . '">' . esc_html__('View warehouse details', 'nalichno-inventory') . '</a>';
            }
        } catch (Throwable $error) {
            echo '<span>' . esc_html__('Warehouse information is unavailable.', 'nalichno-inventory') . '</span>';
        }
        echo '</div>';
    }

    public static function enqueuePickingStyles(): void
    {
        wp_enqueue_style('nalichno-picking', plugins_url('picking.css', __FILE__), [], Plugin::VERSION);
    }

    public function assets(string $hook): void
    {
        if (in_array(get_current_screen()?->id, ['shop_order', 'woocommerce_page_wc-orders'], true) && $this->ready()) {
            self::enqueuePickingStyles();
        }
        if (in_array($hook, ['post.php','post-new.php'], true) && get_current_screen()?->post_type === 'product' && current_user_can(Permissions::VIEW)) {
            wp_enqueue_style('nalichno-product-allocation',plugins_url('product-allocation.css',__FILE__),[],substr(hash_file('sha256',__DIR__.'/product-allocation.css'),0,12));
            wp_enqueue_script('nalichno-product-allocation',plugins_url('product-allocation.js',__FILE__),['jquery'],substr(hash_file('sha256',__DIR__.'/product-allocation.js'),0,12),true);
            wp_localize_script('nalichno-product-allocation','nalichnoAllocationText',[
                'unknown'=>__('Choose a suggested bin or scan its exact code.','nalichno-inventory'),
                'ambiguous'=>__('This label matches more than one bin. Select a full Room / Bin label.','nalichno-inventory'),
                'pending'=>__('Unable to confirm the allocation. Retry the same request before making another move.','nalichno-inventory'),
                'retry'=>__('Retry same allocation','nalichno-inventory'),
                'refresh'=>__('Stock or the bin changed. Refresh this block before continuing.','nalichno-inventory'),
                'saving'=>__('Allocating…','nalichno-inventory'),
                'storage'=>__('Unable to retain this request safely. Use extended allocation.','nalichno-inventory'),
                'move'=>__('Move stock','nalichno-inventory'),
                // translators: %d: units available to allocate.
                'availableAllocate'=>__('Available to allocate: %d','nalichno-inventory'),
                // translators: %d: units available to move.
                'available'=>__('Available to move: %d','nalichno-inventory'),
                'chooseSource'=>__('Choose source','nalichno-inventory'),
                'sameBin'=>__('Choose a destination different from the source bin.','nalichno-inventory'),
                'unallocated'=>__('Unallocated','nalichno-inventory'),
            ]);
        }

        if ($hook !== 'edit.php' || get_current_screen()?->post_type !== 'product' || !$this->ready()) {
            return;
        }
        $version = substr(hash('sha256', file_get_contents(__DIR__ . '/product-list.css') . file_get_contents(__DIR__ . '/product-list.js')), 0, 20);
        wp_enqueue_style('nalichno-product-list', plugins_url('product-list.css', __FILE__), [], $version);
        wp_enqueue_script('nalichno-product-list', plugins_url('product-list.js', __FILE__), ['jquery'], $version, true);
        wp_localize_script('nalichno-product-list', 'nalichnoProductList', ['label' => __('Products and warehouse inventory', 'nalichno-inventory'), 'hint' => __('Scroll horizontally to see all product columns.', 'nalichno-inventory')]);
    }

    public function boxes(): void
    {
        if (!$this->ready()) {
            return;
        }
        add_meta_box('nalichno_product_inventory', __('Warehouse quantities and bins', 'nalichno-inventory'), [$this, 'productBox'], 'product', 'normal', 'default');
        foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_meta_box('nalichno_order_picking', __('Warehouse picking list', 'nalichno-inventory'), [$this, 'orderBox'], $screen, 'normal', 'default');
        }
    }

    public function productBox(object $post): void
    {
        if (!$this->ready()) {
            return;
        }
        $product = wc_get_product((int) $post->ID);
        if ($product && $product->is_type('variable')) {
            echo '<p>' . esc_html__('Stock belongs to each exact variation. Open a variation to allocate its quantity.', 'nalichno-inventory') . '</p>';
            foreach (array_slice($product->get_children(), 0, 50) as $child) {
                $item = wc_get_product($child);
                echo '<h4>' . esc_html($item ? Catalogue::label($item) : '#' . $child) . '</h4>';
                $this->summary((int) $child);
            }
            if (count($product->get_children()) > 50) {
                echo '<p>' . esc_html__('The first 50 variations are shown. Use the Variations panel for the others.', 'nalichno-inventory') . '</p>';
            }
        } else {
            $this->summary((int) $post->ID);
        }
    }

    public function variation(int $loop, array $data, object $variation): void
    {
        if ($this->ready()) {
            echo '<div class="form-row form-row-full"><h4>' . esc_html__('Warehouse quantities and bins', 'nalichno-inventory') . '</h4>';
            $this->summary((int) $variation->ID);
            echo '</div>';
        }
    }

    public function summary(int $id): void
    {
        if (!$this->ready()) {
            return;
        }
        try {
            $product = wc_get_product($id);
            if ($product && $product->is_type('variable')) {
                echo esc_html__('Choose an exact variation.', 'nalichno-inventory');
                return;
            }
            (new ProductAllocationBlock($this->db))->render($id);
        } catch (Throwable $error) {
            echo esc_html__('Warehouse information is unavailable.', 'nalichno-inventory');
        }
    }

    public function orderBox(object $object): void
    {
        $order = $object instanceof \WC_Order ? $object : wc_get_order((int) ($object->ID ?? 0));
        if (!$this->ready() || !$order || !current_user_can('edit_shop_orders') || !current_user_can('edit_shop_order', $order->get_id())) {
            return;
        }
        try {
            $this->picking($order);
            $url = wp_nonce_url(add_query_arg(['action' => 'nalichno_picking', 'order_id' => $order->get_id()], admin_url('admin-post.php')), 'nalichno_picking_' . $order->get_id());
            echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url($url) . '">' . esc_html__('Print picking list', 'nalichno-inventory') . '</a></p>';
        } catch (Throwable $error) {
            echo esc_html__('Warehouse information is unavailable.', 'nalichno-inventory');
        }
    }

    public function picking(\WC_Order $order): void
    {
        if ((new WorkflowScreen($this->db))->pickingSummary($order)) {
            return;
        }
        $list = (new PickingList($this->availability))->forOrder($order);
        echo '<p>' . esc_html__('Suggested bins from current warehouse counts. Recheck quantities before picking. Viewing or printing does not reserve or deduct stock.', 'nalichno-inventory') . '</p>';
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Product', 'nalichno-inventory'), __('Units to pick', 'nalichno-inventory'), __('Room / bin', 'nalichno-inventory'), __('Shortage', 'nalichno-inventory'), __('Status', 'nalichno-inventory')] as $heading) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($list['lines'] as $line) {
            echo '<tr><td>' . esc_html($line['name']) . '</td><td>' . esc_html((string) $line['required']) . '</td><td>';
            foreach ($line['suggestions'] as $bin) {
                echo '<p><label class="nalichno-picking-bin"><input type="checkbox"> ' . esc_html($bin['room'] . ' / ' . $bin['bin']) . ': <strong>' . (int) $bin['quantity'] . '</strong></label></p>';
            }
            echo '</td><td>' . ($line['state'] === 'shortage' ? (int) $line['shortage'] : '—') . '</td><td>' . esc_html(self::state($line['state'])) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function state(string $state): string
    {
        return match ($state) {
            'ready' => __('Ready to pick', 'nalichno-inventory'),
            'external' => __('External warehouse transfer', 'nalichno-inventory'),
            'shortage' => __('Insufficient allocated stock', 'nalichno-inventory'),
            'nothing' => __('Nothing left to pick', 'nalichno-inventory'),
            'virtual' => __('No physical picking required', 'nalichno-inventory'),
            'closed' => __('Closed order: do not pick', 'nalichno-inventory'),
            'fractional' => __('Fractional quantity needs review', 'nalichno-inventory'),
            'review' => __('Reserved, held or inconsistent stock needs review', 'nalichno-inventory'),
            'unavailable' => __('Product identity needs review', 'nalichno-inventory'),
            default => __('No local opening stock recorded.', 'nalichno-inventory'),
        };
    }

    public function orders(): void
    {
        if (!$this->ready() || !current_user_can('edit_shop_orders')) {
            return;
        }
        (new OrdersWorkbenchScreen($this->db))->render();
    }

    public function printPicking(): void
    {
        $id = WorkbenchUi::id('order_id');
        if (!$this->ready() || !current_user_can('edit_shop_orders') || !current_user_can('edit_shop_order', $id)) {
            wp_die(esc_html__('You do not have permission to view this picking list.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        check_admin_referer('nalichno_picking_' . $id);
        $order = wc_get_order($id);
        if (!$order) {
            wp_die(esc_html__('Order not found.', 'nalichno-inventory'), '', ['response' => 404]);
        }
        nocache_headers();
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
        self::enqueuePickingStyles();
        wp_enqueue_script('nalichno-picking-print', plugins_url('picking-print.js', __FILE__), [], Plugin::VERSION, true);
        $title = __('Picking list', 'nalichno-inventory') . ' #' . $order->get_order_number();
        echo '<!doctype html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>' . esc_html($title) . '</title>';
        wp_print_styles(['nalichno-picking']);
        echo '</head><body class="nalichno-picking-print"><h1>' . esc_html($title) . '</h1><p>' . esc_html__('Generated at (UTC)', 'nalichno-inventory') . ': ' . esc_html(gmdate('Y-m-d H:i:s')) . '</p><button id="nalichno-print" type="button">' . esc_html__('Print', 'nalichno-inventory') . '</button>';
        $this->picking($order);
        wp_print_scripts(['nalichno-picking-print']);
        echo '</body></html>';
        exit;
    }
}
