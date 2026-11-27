<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Workflow;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use OctavaWMS\WooCommerceInventory\External\Checkout as ExternalCheckout;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Schema, StorageException};
use Throwable;

/** Hooks affect only explicitly enrolled items. Native shipping remains independent. */
final class Bridge
{
    private Projection $projection;
    private Orders $orders;
    private ExternalCheckout $external;
    private bool $running = false;

    public function __construct(private readonly Database $db)
    {
        $this->projection = new Projection($db);
        $this->orders = new Orders($db, new Commands($db));
        $this->external = new ExternalCheckout($db);
    }

    public function register(): void
    {
        foreach (['woocommerce_product_get_', 'woocommerce_product_variation_get_'] as $prefix) {
            add_filter($prefix . 'stock_quantity', [$this, 'quantity'], PHP_INT_MAX, 2);
            add_filter($prefix . 'stock_status', [$this, 'status'], PHP_INT_MAX, 2);
            add_filter($prefix . 'manage_stock', [$this, 'manage'], PHP_INT_MAX, 2);
            add_filter($prefix . 'backorders', [$this, 'backorders'], PHP_INT_MAX, 2);
        }
        add_filter('woocommerce_get_stock_html', [$this, 'stockHtml'], PHP_INT_MAX, 2);
        add_filter('woocommerce_update_product_stock_query', [$this, 'stockQuery'], PHP_INT_MAX, 4);
        add_filter('woocommerce_query_for_reserved_stock', [$this, 'holdQuery'], PHP_INT_MAX, 3);
        foreach (['add', 'update', 'delete'] as $action) {
            add_filter($action . '_post_metadata', [$this, 'guardMeta'], PHP_INT_MAX, 5);
            add_filter($action . '_order_item_metadata', [$this, 'guardReduced'], PHP_INT_MAX, 5);
        }
        add_filter('woocommerce_order_item_get__reduced_stock', [$this, 'reducedMeta'], PHP_INT_MAX, 2);
        add_filter('woocommerce_is_purchasable', [$this, 'purchasable'], PHP_INT_MAX, 2);
        add_filter('woocommerce_variation_is_purchasable', [$this, 'purchasable'], PHP_INT_MAX, 2);
        add_filter('woocommerce_get_availability_text', [$this, 'availabilityText'], PHP_INT_MAX, 2);
        add_filter('rest_post_dispatch', [$this, 'storeResponse'], PHP_INT_MAX, 3);
        add_filter('woocommerce_can_reduce_order_stock', [$this, 'nativeOrderStock'], PHP_INT_MAX, 2);
        add_filter('woocommerce_can_restore_order_stock', [$this, 'nativeOrderStock'], PHP_INT_MAX, 2);
        add_filter('woocommerce_can_restock_refunded_items', [$this, 'nativeOrderStock'], PHP_INT_MAX, 2);
        foreach (['processing', 'on-hold', 'pending', 'failed', 'cancelled', 'refunded', 'completed'] as $status) {
            add_action('woocommerce_order_status_' . $status, [$this, 'synchronize'], 5);
        }
        add_action('woocommerce_after_order_object_save', [$this, 'synchronize'], 20);
        add_action('woocommerce_saved_order_items', [$this, 'synchronize'], 20);
        add_action('woocommerce_order_refunded', [$this, 'synchronize'], 20);
        add_action('woocommerce_rest_insert_shop_order_object', [$this, 'synchronize'], 20);
        add_action('woocommerce_checkout_order_created', [$this, 'checkout'], 20);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'checkout'], 20);
        add_action('woocommerce_checkout_create_order_line_item', [$this->external, 'createItem'], 20, 4);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this->external, 'refreshDraft'], 20, 2);
        add_action('woocommerce_before_pay_action', [$this->external, 'validateOrderPay']);
        add_filter('woocommerce_order_item_product', [$this->external, 'orderProduct'], PHP_INT_MAX, 2);
        add_filter('woocommerce_add_to_cart_validation', [$this->external, 'validateAdd'], 20, 4);
        add_filter('woocommerce_update_cart_validation', [$this->external, 'validateUpdate'], 20, 4);
        add_action('woocommerce_check_cart_items', [$this->external, 'validateCart']);
        add_action('woocommerce_store_api_validate_cart_item', [$this->external, 'validateStoreItem']);
        add_filter('woocommerce_get_item_data', [$this->external, 'cartDisplay'], 10, 2);
        add_filter('woocommerce_order_item_display_meta_key', [$this->external, 'displayMetaKey'], 10, 2);
        add_action('woocommerce_after_order_itemmeta', [$this->external, 'staffSource'], 10, 2);

    }

    private function ready(): bool
    {
        return (int) get_option(Schema::OPTION) === Schema::VERSION;
    }

    private function enabled(int $id): bool
    {
        return $this->ready() && $this->projection->enabled($id);
    }

    private function onlineQuantity(int $id): int
    {
        return get_option('woocommerce_manage_stock') === 'yes' ? $this->projection->quantity($id) : 0;
    }

    public function quantity(mixed $value, \WC_Product $product): mixed
    {
        try {
            return $this->enabled($product->get_id()) ? $this->onlineQuantity($product->get_id()) : $value;
        } catch (Throwable $e) {
            return 0;
        }
    }

    public function status(mixed $value, \WC_Product $product): mixed
    {
        if ($this->external->isOrderTransferProduct($product)) {
            return 'onbackorder';
        }
        try {
            $id = $product->get_id();
            if (!$this->enabled($id)) {
                return $value;
            }
            if ($this->onlineQuantity($id) > 0) {
                return 'instock';
            }
            return $this->external->available($product) ? 'onbackorder' : 'outofstock';
        } catch (Throwable $e) {
            return 'outofstock';
        }
    }

    public function manage(mixed $value, \WC_Product $product): mixed
    {
        if ($this->external->isOrderTransferProduct($product)) {
            return false;
        }
        return $this->enabled($product->get_id()) ? true : $value;
    }

    public function backorders(mixed $value, \WC_Product $product): mixed
    {
        if ($this->external->isOrderTransferProduct($product)) {
            return 'yes';
        }
        if (!$this->enabled($product->get_id())) {
            return $value;
        }
        return $this->external->available($product) ? 'yes' : 'no';
    }

    public function stockHtml(string $html, \WC_Product $product): string
    {
        if (!$this->enabled($product->get_id())) {
            return $html;
        }
        return $this->onlineQuantity($product->get_id()) > 0 ? '<p class="stock in-stock">' . esc_html__('In stock', 'nalichno-inventory') . '</p>' : '<p class="stock out-of-stock">' . esc_html__('Out of stock', 'nalichno-inventory') . '</p>';
    }

    public function stockQuery(string $sql, int $id, mixed $quantity, string $operation): string
    {
        return $this->enabled($id) ? $this->projection->guardedStockQuery($id) : $sql;
    }

    public function holdQuery(string $sql, int $id, int $except): string
    {
        if (!$this->enabled($id)) {
            return $sql;
        }
        return $this->projection->holdQuery($id, $except);
    }

    public function guardMeta(mixed $check, int $id, string $key, mixed $value, mixed $extra): mixed
    {
        if (in_array($key, ['_stock', '_stock_status', '_manage_stock', '_backorders'], true) && $this->enabled($id)) {
            do_action('nalichno_stock_write_blocked', $id, $key);
            return false;
        }
        return $check;
    }

    public function guardReduced(mixed $check, int $item, string $key, mixed $value, mixed $extra): mixed
    {
        if ($key === '_reduced_stock') {
            $pid = (int) (wc_get_order_item_meta($item, '_variation_id', true) ?: wc_get_order_item_meta($item, '_product_id', true));
            if ($this->enabled($pid)) {
                return false;
            }
        }
        return $check;
    }

    public function reducedMeta(mixed $value, \WC_Order_Item_Product $item): mixed
    {
        return $this->enabled((int) ($item->get_variation_id() ?: $item->get_product_id())) ? 0 : $value;
    }

    public function nativeOrderStock(bool $allowed, \WC_Order $order): bool
    {
        $managed = $unmanaged = false;
        foreach ($order->get_items('line_item') as $item) {
            $pid = (int) ($item->get_variation_id() ?: $item->get_product_id());
            if (ExternalCheckout::isTransfer($item) || $this->enabled($pid)) {
                $managed = true;
            } else {
                $unmanaged = true;
            }
        }
        return $managed && !$unmanaged ? false : $allowed;
    }

    public function synchronize(mixed $object): void
    {
        if (!$this->ready() || $this->running) {
            return;
        }
        $order = $object instanceof \WC_Order ? $object : (is_numeric($object) ? wc_get_order((int) $object) : false);
        if (!$order || $order instanceof \WC_Order_Refund) {
            return;
        }
        $this->running = true;
        try {
            if ($order->has_status(['processing', 'on-hold', 'completed']) && !$this->external->committed($order)) {
                throw new StorageException('external_transfer_needs_review');
            }
            $this->orders->synchronize($order, 0);
            if ($order->get_meta('_nalichno_workflow_error') !== '') {
                $order->delete_meta_data('_nalichno_workflow_error');
                $order->save_meta_data();
            }
        } catch (Throwable $e) {
            $code = $e instanceof StorageException ? $e->getMessage() : 'workflow_unavailable';
            if ($order->get_meta('_nalichno_workflow_error') !== $code) {
                $order->update_meta_data('_nalichno_workflow_error', $code);
                $order->save_meta_data();
                $order->add_order_note(__('Warehouse reservation needs review; dispatch is blocked.', 'nalichno-inventory') . ' [' . $code . ']');
            }
        } finally {
            $this->running = false;
        }
    }

    public function checkout(\WC_Order $order): void
    {
        $this->reserveLocalCheckout($order);
        try {
            $this->external->commit($order);
        } catch (Throwable $error) {
            wc_release_stock_for_order($order);
            if (doing_action('woocommerce_store_api_checkout_order_processed')) {
                throw new RouteException('nalichno_external_checkout_shortage', esc_html(ExternalCheckout::message()), 409);
            }
            throw new \WC_Data_Exception('nalichno_external_checkout_shortage', esc_html(ExternalCheckout::message()));
        }
    }

    private function reserveLocalCheckout(\WC_Order $order): void
    {
        if ($this->ready() && $order->has_status(['pending', 'checkout-draft']) && $this->orders->demand($order) !== []) {
            // Core classic/block checkout may already have created the same hold. Do not
            // issue an identical native UPSERT: affected_rows=0 is treated as a shortage.
            $needed = [];
            foreach ($this->orders->demand($order) as $line) {
                $needed[$line['product_id']] = ($needed[$line['product_id']] ?? 0) + $line['quantity'];
            }
            $rows = $this->db->rows('SELECT product_id,stock_quantity FROM `' . $this->projection->core('wc_reserved_stock') . '` WHERE order_id=%d AND expires>NOW()', [$order->get_id()]);
            $existing = array_column($rows, 'stock_quantity', 'product_id');
            $covered = true;
            foreach ($needed as $pid => $qty) {
                $covered = $covered && (int) ($existing[$pid] ?? 0) >= $qty;
            }
            if (!$covered) {
                wc_reserve_stock_for_order($order);
                $rows = $this->db->rows('SELECT product_id,stock_quantity FROM `' . $this->projection->core('wc_reserved_stock') . '` WHERE order_id=%d AND expires>NOW()', [$order->get_id()]);
                $existing = array_column($rows, 'stock_quantity', 'product_id');
                foreach ($needed as $pid => $qty) {
                    if ((int) ($existing[$pid] ?? 0) < $qty) {
                        throw new \WC_Data_Exception('nalichno_checkout_holds_required', esc_html__('Stock could not be reserved. Please refresh your cart and try again.', 'nalichno-inventory'));
                    }
                }
            }
        }
    }

    public function purchasable(bool $value, \WC_Product $product): bool
    {
        if (!$value || !$this->enabled($product->get_id())) {
            return $value;
        }
        return $this->onlineQuantity($product->get_id()) > 0 || $this->external->available($product);
    }

    public function availabilityText(string $value, \WC_Product $product): string
    {
        return $this->enabled($product->get_id()) ? ($this->onlineQuantity($product->get_id()) > 0 ? __('In stock', 'nalichno-inventory') : __('Out of stock', 'nalichno-inventory')) : $value;
    }

    public function storeResponse(mixed $response, mixed $server, \WP_REST_Request $request): mixed
    {
        if (!str_starts_with($request->get_route(), '/wc/store/') || !($response instanceof \WP_REST_Response)) {
            return $response;
        }
        $walk = function (mixed $data) use (&$walk): mixed {
            if (!is_array($data)) {
                return $data;
            }
            if (isset($data['id']) && is_numeric($data['id']) && $this->enabled((int) $data['id'])) {
                if (array_key_exists('low_stock_remaining', $data)) {
                    $data['low_stock_remaining'] = null;
                }
                if (isset($data['stock_availability'])) {
                    $data['stock_availability'] = (array) $data['stock_availability'];
                    $data['stock_availability']['text'] = $this->onlineQuantity((int) $data['id']) > 0 ? __('In stock', 'nalichno-inventory') : __('Out of stock', 'nalichno-inventory');
                }
            }
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $data[$key] = $walk($value);
                }
            }
            return $data;
        };
        $response->set_data($walk($response->get_data()));
        return $response;
    }

    public function unregister(): void
    {
        global $wp_filter;
        foreach ($wp_filter as $hook => $callbacks) {
            foreach ($callbacks->callbacks as $priority => $list) {
                foreach ($list as $callback) {
                    if (is_array($callback['function']) && in_array($callback['function'][0], [$this, $this->external], true)) {
                        remove_filter($hook, $callback['function'], $priority);
                    }
                }
            }
        }
    }
}
