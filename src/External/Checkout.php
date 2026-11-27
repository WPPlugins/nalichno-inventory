<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\External;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Schema, Stock, StorageException};
use OctavaWMS\WooCommerceInventory\Workflow\Projection;
use Throwable;

final class Checkout
{
    public const SOURCE = '_nalichno_external_transfer';
    public const LEAD = 'nalichno_transfer_lead_time';
    private const ORDER = '_nalichno_has_external_transfer';
    private const OPERATION = 'external.checkout';

    private Projection $projection;
    private Commands $commands;
    private ExternalStock $stock;
    private \WeakMap $transferProducts;

    public function __construct(private readonly Database $db)
    {
        $this->projection = new Projection($db);
        $this->commands = new Commands($db);
        $this->stock = new ExternalStock($db, $this->commands);
        $this->transferProducts = new \WeakMap();
    }

    private function offer(\WC_Product $product): ?array
    {
        try {
            $id = $product->get_id();
            if (ExternalSchema::configured() && (int) get_option(Schema::OPTION) === Schema::VERSION
                && get_option('woocommerce_manage_stock') === 'yes'
                && $this->projection->enabled($id) && $this->projection->quantity($id) === 0) {
                return $this->stock->publicItems($id)[0] ?? null;
            }
        } catch (Throwable $error) {
            // The local path remains available if reading external stock fails.
        }
        return null;
    }

    public function available(\WC_Product $product): bool
    {
        return $this->offer($product) !== null;
    }

    public static function isTransfer(\WC_Order_Item_Product $item): bool
    {
        return is_array($item->get_meta(self::SOURCE, true));
    }

    public function orderProduct(mixed $product, \WC_Order_Item_Product $item): mixed
    {
        if (!$product instanceof \WC_Product || !self::isTransfer($item)) {
            return $product;
        }
        // Woo reads this object for native holds and stock mutations. Its transfer
        // routing is fixed even if the current storefront availability changes.
        $product = clone $product;
        $this->transferProducts[$product] = true;
        return $product;
    }

    public function isOrderTransferProduct(\WC_Product $product): bool
    {
        return isset($this->transferProducts[$product]);
    }

    private function setSource(\WC_Order_Item_Product $item, ?array $offer): void
    {
        if ($offer === null) {
            $item->delete_meta_data(self::SOURCE);
            $item->delete_meta_data(self::LEAD);
            return;
        }
        $item->update_meta_data(self::SOURCE, ExternalStock::transferSource($offer));
        $item->update_meta_data(self::LEAD, ExternalStock::leadTime($offer));
    }

    public function createItem(\WC_Order_Item_Product $item, string $key, array $values, \WC_Order $order): void
    {
        $product = $values['data'] ?? null;
        $offer = $product instanceof \WC_Product ? $this->offer($product) : null;
        if ($offer !== null) {
            $this->setSource($item, $offer);
            $order->update_meta_data(self::ORDER, 'yes');
        }
    }

    public function refreshDraft(\WC_Order $order, \WP_REST_Request $request): void
    {
        if ($request->get_method() !== 'POST' || !preg_match('#^/wc/store/(?:v[0-9]+/)?checkout/?$#D', $request->get_route())
            || !$order->has_status('checkout-draft')) {
            return;
        }
        // A draft can be reused even when stock has moved since its cart hash was saved.
        $hasTransfer = false;
        foreach ($order->get_items('line_item') as $item) {
            $product = wc_get_product($item->get_variation_id() ?: $item->get_product_id());
            $offer = $product ? $this->offer($product) : null;
            if ($offer !== null || self::isTransfer($item)) {
                $this->setSource($item, $offer);
                $item->save_meta_data();
            }
            $hasTransfer = $hasTransfer || $offer !== null;
        }
        if ($hasTransfer) {
            $order->update_meta_data(self::ORDER, 'yes');
        } elseif ($order->get_meta(self::ORDER) !== '') {
            $order->delete_meta_data(self::ORDER);
        }
    }

    private static function quantity(mixed $quantity): int
    {
        if (!is_numeric($quantity) || $quantity < 1 || $quantity > Stock::MAX_QUANTITY || floor((float) $quantity) !== (float) $quantity) {
            throw new StorageException('external_checkout_shortage');
        }
        return (int) $quantity;
    }

    private function demand(\WC_Order $order): array
    {
        $lines = [];
        foreach ($order->get_items('line_item') as $item) {
            if (!self::isTransfer($item)) {
                continue;
            }
            $id = $item->get_variation_id() ?: $item->get_product_id();
            $source = $item->get_meta(self::SOURCE);
            if (isset($lines[$id]) && $lines[$id]['source'] !== $source) {
                throw new StorageException('external_checkout_shortage');
            }
            $quantity = self::quantity($item->get_quantity());
            $lines[$id] = ['source' => $source, 'quantity' => self::quantity(($lines[$id]['quantity'] ?? 0) + $quantity)];
        }
        ksort($lines, SORT_NUMERIC);
        return $lines;
    }

    private function key(\WC_Order $order): string
    {
        return 'nalichno-external-order-' . $order->get_id();
    }

    private function isCheckoutOrder(\WC_Order $order): bool
    {
        if ($order->get_meta(self::ORDER) === 'yes') {
            return true;
        }
        foreach ($order->get_items('line_item') as $item) {
            if (self::isTransfer($item)) {
                return true;
            }
        }
        return false;
    }

    public function commit(\WC_Order $order): void
    {
        if (!$this->isCheckoutOrder($order)) {
            return;
        }

        $lines = $this->demand($order);
        if (!$lines || !$order->get_id()) {
            throw new StorageException('external_checkout_shortage');
        }
        $payload = ['order_id' => $order->get_id(), 'lines' => $lines];
        $this->commands->runAutomation($this->key($order), self::OPERATION, $payload, function (string $command) use ($order, $lines): array {
            if (get_option('woocommerce_manage_stock') !== 'yes') {
                throw new StorageException('external_checkout_shortage');
            }
            foreach ($lines as $id => $line) {
                // Read the local path under its existing balance lock. Never write to it.
                if ($this->projection->quantity($id, true) > 0 || !$this->projection->enabled($id, true)) {
                    throw new StorageException('external_checkout_shortage');
                }
            }
            uasort($lines, static fn (array $left, array $right): int => $left['source']['warehouse_id'] <=> $right['source']['warehouse_id']);
            foreach ($lines as $id => $line) {
                $this->stock->sellForCheckout($order->get_id(), $id, $line['source'], $line['quantity'], $command);
            }
            return ['committed' => true];
        });
    }

    public function committed(\WC_Order $order): bool
    {
        if (!$this->isCheckoutOrder($order)) {
            return true;
        }
        try {
            $lines = $this->demand($order);
            $table = $this->db->table('commands');
            $receipt = $this->db->scalar("SELECT request_hash FROM `$table` WHERE command_key=%s AND result IS NOT NULL", [hash('sha256', $this->key($order))]);
            return $lines && hash_equals(Commands::fingerprint(0, self::OPERATION, ['order_id' => $order->get_id(), 'lines' => $lines]), (string) $receipt);
        } catch (Throwable $error) {
            return false;
        }
    }

    public function validateOrderPay(\WC_Order $order): void
    {
        if (!$this->committed($order)) {
            wc_add_notice(self::message(), 'error');
        }
    }

    public static function message(): string
    {
        return __('The requested external stock could not be reserved. Review your cart and try again.', 'nalichno-inventory');
    }

    private function cartTotal(\WC_Cart $cart, int $id, string $skip = ''): float
    {
        $quantity = 0.0;
        foreach ($cart->get_cart() as $key => $line) {
            if ($key !== $skip && $line['data']->get_id() === $id) {
                $quantity += (float) $line['quantity'];
            }
        }
        return $quantity;
    }

    private function exceedsOffer(\WC_Product $product, float $total): bool
    {
        $offer = $this->offer($product);
        return $offer !== null && ($total > (int) $offer['quantity'] || floor($total) !== $total);
    }

    public function validateAdd(bool $passed, int $productId, mixed $quantity, int $variationId = 0): bool
    {
        $cart = WC()->cart;
        if (!$passed || !$cart) {
            return $passed;
        }
        $product = wc_get_product($variationId ?: $productId);
        if ($product && $this->exceedsOffer($product, (float) $quantity + $this->cartTotal($cart, $product->get_id()))) {
            wc_add_notice(self::message(), 'error');
            return false;
        }
        return $passed;
    }

    public function validateUpdate(bool $passed, string $key, array $line, mixed $quantity): bool
    {
        if ($passed && $quantity > 0 && $this->exceedsOffer($line['data'], (float) $quantity + $this->cartTotal(WC()->cart, $line['data']->get_id(), $key))) {
            wc_add_notice(self::message(), 'error');
            return false;
        }
        return $passed;
    }

    public function validateCart(): void
    {
        $cart = WC()->cart;
        if (!$cart) {
            return;
        }
        $products = [];
        $totals = [];
        foreach ($cart->get_cart() as $line) {
            $id = $line['data']->get_id();
            $products[$id] = $line['data'];
            $totals[$id] = ($totals[$id] ?? 0.0) + (float) $line['quantity'];
        }
        foreach ($products as $id => $product) {
            if ($this->exceedsOffer($product, $totals[$id])) {
                wc_add_notice(self::message(), 'error');
                return;
            }
        }
    }

    public function validateStoreItem(\WC_Product $product): void
    {
        if ($this->exceedsOffer($product, $this->cartTotal(WC()->cart, $product->get_id()))) {
            throw new RouteException('nalichno_external_checkout_shortage', esc_html(self::message()), 409);
        }
    }

    public function cartDisplay(array $data, array $line): array
    {
        $offer = $this->offer($line['data']);
        if ($offer !== null) {
            $data[] = ['key' => __('Transfer lead time', 'nalichno-inventory'), 'value' => ExternalStock::leadTime($offer)];
        }
        return $data;
    }

    public function displayMetaKey(string $label, \WC_Meta_Data $meta): string
    {
        return $meta->key === self::LEAD ? __('Transfer lead time', 'nalichno-inventory') : $label;
    }

    public function staffSource(int $id, mixed $item): void
    {
        if ($item instanceof \WC_Order_Item_Product && self::isTransfer($item) && current_user_can('edit_shop_order', $item->get_order_id())) {
            echo '<p>' . esc_html__('External warehouse', 'nalichno-inventory') . ': ' . esc_html($item->get_meta(self::SOURCE)['code']) . '</p>';
        }
    }
}
