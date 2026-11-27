<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Workflow;

use OctavaWMS\WooCommerceInventory\Catalogue;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Stock, StorageException};
use OctavaWMS\WooCommerceInventory\Warehouse\Availability;

final class Enrollment
{
    private Projection $projection;

    public function __construct(private readonly Database $db, private readonly Commands $commands)
    {
        $this->projection = new Projection($db);
    }

    public function conflicts(): array
    {
        global $wp_filter;
        $issues = [];
        foreach (['woocommerce_get_stock_quantity', 'woocommerce_product_get_stock_quantity', 'woocommerce_product_variation_get_stock_quantity', 'woocommerce_update_product_stock_query', 'woocommerce_query_for_reserved_stock'] as $hook) {
            foreach (($wp_filter[$hook]->callbacks ?? []) as $callbacks) {
                foreach ($callbacks as $callback) {
                    $fn = $callback['function'];
                    if (is_array($fn) && ($fn[0] instanceof Bridge || ($fn[0] instanceof \WC_Deprecated_Filter_Hooks && $fn[1] === 'maybe_handle_deprecated_hook'))) {
                        continue;
                    }
                    $issues[] = $hook;
                }
            }
        }
        return array_values(array_unique(array_merge($issues, (array) apply_filters('nalichno_stock_writer_conflicts', []))));
    }

    public function outstanding(int $product): bool
    {
        $orders = wc_get_orders(['type' => 'shop_order', 'status' => ['pending', 'processing', 'on-hold', 'checkout-draft'], 'limit' => 1000]);
        if (count($orders) >= 1000) {
            throw new StorageException('order_reconciliation_required');
        }
        foreach ($orders as $order) {
            foreach ($order->get_items('line_item') as $item) {
                if ((int) ($item->get_variation_id() ?: $item->get_product_id()) === $product && (float) $item->get_quantity() > abs((float) $order->get_qty_refunded_for_item($item->get_id()))) {
                    return true;
                }
            }
        }
        return false;
    }

    public function preflight(int $id): array
    {
        $product = Catalogue::product($id);
        $stock = (new Availability($this->db))->product($id);
        $issues = [];
        if (get_option('woocommerce_manage_stock') !== 'yes') {
            $issues[] = 'woocommerce_stock_disabled';
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WooCommerce's existing checkout hold filter.
        if ((int) get_option('woocommerce_hold_stock_minutes', 60) < 1 || !apply_filters('woocommerce_hold_stock_for_checkout', true)) {
            $issues[] = 'checkout_holds_required';
        }
        if ($product->get_status() !== 'publish' || ($product->is_type('variation') && wc_get_product($product->get_parent_id())->get_status() !== 'publish')) {
            $issues[] = 'product_not_published';
        }
        if ($product->get_meta('_nalichno_identity_pending') === 'yes' || $product->get_meta('_nalichno_condition_group') === 'damaged') {
            $issues[] = 'product_identity_or_condition_pending';
        }
        if ($product->is_type('variation') && wc_get_product($product->get_parent_id())->get_manage_stock('edit')) {
            $issues[] = 'shared_parent_stock';
        }
        if (!$stock || !$stock['consistent'] || $stock['reserved'] !== 0 || $stock['held'] !== 0 || array_sum(array_column(array_filter($stock['positions'], static fn ($p) => $p['pickable']), 'quantity')) !== $stock['physical']) {
            $issues[] = 'stock_reconciliation_required';
        }
        $imports = $this->db->rows('SELECT review FROM `' . $this->db->table('imports') . '` WHERE status IN (\'review\',\'partial\') LIMIT 1001');
        if (count($imports) > 1000) {
            $issues[] = 'import_review_required';
        }
        foreach ($imports as $import) {
            $review = json_decode($import['review'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($review['decisions'] as $decision) {
                if ($decision['state'] === 'pending' && ($decision['product_id'] === $id || in_array($id, $decision['candidates'], true))) {
                    $issues[] = 'import_review_required';
                }
            }
        }
        if ($this->outstanding($id)) {
            $issues[] = 'order_reconciliation_required';
        }
        $writers = $this->conflicts();
        if ($writers !== []) {
            $issues[] = 'competing_stock_writer';
        }
        foreach (['postmeta', 'wc_product_meta_lookup', 'wc_reserved_stock'] as $suffix) {
            $engine = $this->db->scalar('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', [$this->projection->core($suffix)]);
            if (strtolower((string) $engine) !== 'innodb') {
                $issues[] = 'checkout_storage_not_transactional';
            }
        }
        return ['product_id' => $id, 'stock' => $stock, 'woo' => $this->projection->raw($id), 'fingerprint' => $this->projection->fingerprint($id), 'issues' => array_values(array_unique($issues)), 'writers' => $writers];
    }

    public function enable(int $id, int $version, string $fingerprint, bool $cutoverConfirmed, string $reference, string $key, int $actor): array
    {
        if (!$cutoverConfirmed || trim($reference) === '' || strlen($reference) > 255) {
            throw new StorageException('cutover_confirmation_required');
        }
        $preflight = $this->preflight($id);
        if ($preflight['issues'] !== []) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preflight returns internal codes mapped to escaped admin messages.
            throw new StorageException($preflight['issues'][0]);
        }
        $result = $this->commands->run($key, $actor, 'workflow.enroll', compact('id', 'version', 'fingerprint', 'reference'), function () use ($id, $version, $fingerprint, $reference): array {
            $balance = $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` WHERE product_id=%d FOR UPDATE', [$id])[0] ?? null;
            if (!$balance || (int) $balance['version'] !== $version || (int) $balance['reserved'] !== 0 || (int) $balance['held'] !== 0) {
                throw new StorageException('stale_stock');
            }
            $this->projection->lock($id);
            if (!hash_equals($fingerprint, $this->projection->fingerprint($id)) || $this->projection->held($id) > 0 || $this->outstanding($id)) {
                throw new StorageException('order_reconciliation_required');
            }
            $table = $this->db->table('enrollments');
            $previous = $this->db->rows("SELECT * FROM `$table` WHERE product_id=%d FOR UPDATE", [$id])[0] ?? null;
            if ($previous && (int) $previous['enabled'] === 1) {
                throw new StorageException('enrollment_exists');
            }
            $baseline = ['woo' => $this->projection->raw($id), 'stock_version' => $version, 'reference' => $reference];
            if ($previous) {
                $baseline['previous'] = json_decode($previous['baseline'], true, 512, JSON_THROW_ON_ERROR);
                $this->db->execute("UPDATE `$table` SET enabled=1,version=version+1,baseline=%s,updated_at=%s WHERE product_id=%d", [json_encode($baseline, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'), $id]);
            } else {
                $this->db->execute("INSERT INTO `$table` (product_id,enabled,baseline,created_at,updated_at) VALUES (%d,1,%s,%s,%s)", [$id, json_encode($baseline, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
            }
            $this->projection->publish($id);
            return ['product_id' => $id, 'enabled' => true, 'quantity' => $this->projection->quantity($id)];
        });
        $this->projection->refresh([$id]);
        return $result;
    }

    public function disable(int $id, int $version, bool $confirmed, string $key, int $actor): array
    {
        if (!$confirmed || $this->outstanding($id)) {
            throw new StorageException('order_reconciliation_required');
        }
        $result = $this->commands->run($key, $actor, 'workflow.unenroll', compact('id', 'version'), function () use ($id, $version): array {
            $b = $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` WHERE product_id=%d FOR UPDATE', [$id])[0] ?? null;
            if (!$b || (int) $b['version'] !== $version || (int) $b['reserved'] !== 0 || (int) $b['held'] !== 0) {
                throw new StorageException('stock_reconciliation_required');
            }
            $this->projection->lock($id);
            if ($this->projection->held($id) > 0 || $this->outstanding($id)) {
                throw new StorageException('order_reconciliation_required');
            }
            if (!$this->projection->enabled($id, true)) {
                throw new StorageException('product_not_enrolled');
            }
            // Hand back the current projection, never stale pre-enrollment quantities.
            $this->projection->publish($id);
            $this->db->execute('UPDATE `' . $this->db->table('enrollments') . '` SET enabled=0,version=version+1,updated_at=%s WHERE product_id=%d', [gmdate('Y-m-d H:i:s'), $id]);
            return ['product_id' => $id, 'enabled' => false];
        });
        $this->projection->refresh([$id]);
        return $result;
    }
}
