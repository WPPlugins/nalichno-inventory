<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Workflow;

use OctavaWMS\WooCommerceInventory\Storage\{Database, StorageException};

/** Scoped Woo projection. SQL writes participate in the same InnoDB transaction as reservations. */
final class Projection
{
    private string $core;

    public function __construct(private readonly Database $db)
    {
        global $wpdb;
        $this->core = $wpdb->prefix;
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $this->core)) {
            throw new StorageException('invalid_table_prefix');
        }
    }

    public function core(string $suffix): string
    {
        if (!in_array($suffix, ['postmeta', 'posts', 'wc_product_meta_lookup', 'wc_reserved_stock', 'wc_orders'], true)) {
            throw new StorageException('invalid_table');
        }
        return $this->core . $suffix;
    }

    public function enabled(int $id, bool $lock = false): bool
    {
        return (int) $this->db->scalar('SELECT enabled FROM `' . $this->db->table('enrollments') . '` WHERE product_id=%d' . ($lock ? ' FOR UPDATE' : ''), [$id]) === 1;
    }

    private function expression(): string
    {
        $positions = $this->db->table('positions');
        $locations = $this->db->table('locations');
        $total = "(SELECT COALESCE(SUM(p.quantity),0) FROM `$positions` p WHERE p.product_id=b.product_id)";
        $allocated = "(SELECT COALESCE(SUM(p.quantity),0) FROM `$positions` p JOIN `$locations` l ON l.id=p.location_id AND l.kind='bin' AND l.active=1 JOIN `$locations` r ON r.id=l.parent_id AND r.kind='room' AND r.active=1 WHERE p.product_id=b.product_id)";
        return "CASE WHEN b.physical=$total THEN GREATEST(0,LEAST(CAST(b.physical AS SIGNED)-CAST(b.held AS SIGNED),$allocated)-CAST(b.reserved AS SIGNED)) ELSE 0 END";
    }

    public function quantity(int $id, bool $lock = false): int
    {
        if ($lock) {
            $b = $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` WHERE product_id=%d FOR UPDATE', [$id])[0] ?? null;
            if (!$b) {
                return 0;
            }
            $p = $this->db->table('positions');
            $l = $this->db->table('locations');
            $rows = $this->db->rows("SELECT p.quantity,l.kind,l.active,r.kind AS room_kind,r.active AS room_active FROM `$p` p LEFT JOIN `$l` l ON l.id=p.location_id LEFT JOIN `$l` r ON r.id=l.parent_id WHERE p.product_id=%d FOR UPDATE", [$id]);
            $total = $active = 0;
            foreach ($rows as $row) {
                $total += (int) $row['quantity'];
                if ($row['kind'] === 'bin' && (int) $row['active'] === 1 && $row['room_kind'] === 'room' && (int) $row['room_active'] === 1) {
                    $active += (int) $row['quantity'];
                }
            }
            return $total === (int) $b['physical'] ? max(0, min((int) $b['physical'] - (int) $b['held'], $active) - (int) $b['reserved']) : 0;
        }
        return (int) $this->db->scalar('SELECT ' . $this->expression() . ' FROM `' . $this->db->table('balances') . '` b WHERE b.product_id=%d', [$id]);
    }

    /** Same sellable expression as quantity(), batched for read-only staff views. */
    public function quantities(array $ids): array
    {
        $result = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        foreach (array_chunk($ids, 200) as $chunk) {
            $holders = implode(',', array_fill(0, count($chunk), '%d'));
            $table = $this->db->table('balances');
            foreach ($this->db->rows('SELECT b.product_id,' . $this->expression() . " AS sellable FROM `$table` b WHERE b.product_id IN ($holders)", $chunk) as $row) {
                $result[(int) $row['product_id']] = (int) $row['sellable'];
            }
        }
        return $result;
    }

    /** Lock order: local balances (caller), core stock row, then checkout holds. */
    public function lock(int $id): void
    {
        $rows = $this->db->rows('SELECT meta_id FROM `' . $this->core('postmeta') . "` WHERE post_id=%d AND meta_key IN ('_stock','_stock_status','_manage_stock','_backorders') ORDER BY meta_id FOR UPDATE", [$id]);
        if ($rows === []) {
            throw new StorageException('woo_stock_missing');
        }
        if ($this->db->rows('SELECT product_id FROM `' . $this->core('wc_product_meta_lookup') . '` WHERE product_id=%d FOR UPDATE', [$id]) === []) {
            throw new StorageException('woo_lookup_missing');
        }
    }

    public function held(int $id, int $exceptOrder = 0): int
    {
        $holds = $this->core('wc_reserved_stock');
        $res = $this->db->table('reservations');
        if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $join = '`' . $this->core('wc_orders') . "` o ON o.id=h.order_id";
            $status = "o.status IN ('wc-pending','wc-checkout-draft','wc-processing','wc-on-hold')";
        } else {
            $join = '`' . $this->core('posts') . "` o ON o.ID=h.order_id";
            $status = "o.post_status IN ('wc-pending','wc-checkout-draft','wc-processing','wc-on-hold')";
        }
        $rows = $this->db->rows("SELECT h.stock_quantity FROM `$holds` h JOIN $join WHERE $status AND h.product_id=%d AND h.order_id<>%d AND h.expires>NOW() AND NOT EXISTS (SELECT 1 FROM `$res` r WHERE r.order_id=h.order_id AND r.product_id=h.product_id) FOR UPDATE", [$id, $exceptOrder]);
        $total = 0;
        foreach ($rows as $r) {
            if (!is_numeric($r['stock_quantity']) || floor((float) $r['stock_quantity']) !== (float) $r['stock_quantity']) {
                throw new StorageException('fractional_checkout_hold');
            }
            $total += (int) $r['stock_quantity'];
        }
        return $total;
    }


    /** Include a hold during the status-save / local-confirmation gap. */
    public function holdQuery(int $id, int $exceptOrder): string
    {
        $h = $this->core('wc_reserved_stock');
        $r = $this->db->table('reservations');
        if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $join = '`' . $this->core('wc_orders') . '` o ON o.id=h.order_id';
            $status = "o.status IN ('wc-pending','wc-checkout-draft','wc-processing','wc-on-hold')";
        } else {
            $join = '`' . $this->core('posts') . '` o ON o.ID=h.order_id';
            $status = "o.post_status IN ('wc-pending','wc-checkout-draft','wc-processing','wc-on-hold')";
        }
        return $this->db->prepare("SELECT COALESCE(SUM(h.stock_quantity),0) FROM `$h` h JOIN $join WHERE $status AND h.product_id=%d AND h.order_id<>%d AND h.expires>NOW() AND NOT EXISTS (SELECT 1 FROM `$r` r WHERE r.order_id=h.order_id AND r.product_id=h.product_id)", [$id, $exceptOrder]);
    }

    public function releaseHold(int $order, int $product): void
    {
        $this->db->execute('DELETE FROM `' . $this->core('wc_reserved_stock') . '` WHERE order_id=%d AND product_id=%d', [$order, $product]);
    }

    public function raw(int $id): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT meta_key,meta_value FROM `' . $this->core('postmeta') . "` WHERE post_id=%d AND meta_key IN ('_stock','_stock_status','_manage_stock','_backorders')", [$id]) as $row) {
            if (isset($out[$row['meta_key']])) {
                throw new StorageException('duplicate_woo_stock_meta');
            }
            $out[$row['meta_key']] = $row['meta_value'];
        }
        ksort($out);
        return $out;
    }

    public function fingerprint(int $id): string
    {
        return hash('sha256', json_encode($this->raw($id), JSON_THROW_ON_ERROR));
    }

    private function meta(int $id, string $key, string $value): void
    {
        $table = $this->core('postmeta');
        if ($this->db->scalar("SELECT meta_id FROM `$table` WHERE post_id=%d AND meta_key=%s", [$id, $key]) === null) {
            $this->db->execute("INSERT INTO `$table` (post_id,meta_key,meta_value) VALUES (%d,%s,%s)", [$id, $key, $value]);
        } else {
            $this->db->execute("UPDATE `$table` SET meta_value=%s WHERE post_id=%d AND meta_key=%s", [$value, $id, $key]);
        }
    }

    public function publish(int $id): void
    {
        $qty = $this->quantity($id, true);
        foreach (['_stock' => (string) $qty, '_stock_status' => $qty > 0 ? 'instock' : 'outofstock', '_manage_stock' => 'yes', '_backorders' => 'no'] as $key => $value) {
            $this->meta($id, $key, $value);
        }
        $this->db->execute('UPDATE `' . $this->core('wc_product_meta_lookup') . '` SET stock_quantity=%d,stock_status=%s WHERE product_id=%d', [$qty, $qty > 0 ? 'instock' : 'outofstock', $id]);
    }

    /** A competing core/importer stock change can only re-project authoritative local stock. */
    public function guardedStockQuery(int $id): string
    {
        $balances = $this->db->table('balances');
        $enroll = $this->db->table('enrollments');
        $meta = $this->core('postmeta');
        return $this->db->prepare("UPDATE `$balances` b STRAIGHT_JOIN `$enroll` e ON e.product_id=b.product_id AND e.enabled=1 STRAIGHT_JOIN `$meta` m ON m.post_id=b.product_id AND m.meta_key='_stock' SET m.meta_value=" . $this->expression() . ' WHERE b.product_id=%d', [$id]);
    }

    public function refresh(array $products): void
    {
        foreach (array_unique($products) as $id) {
            wp_cache_delete($id, 'post_meta');
            clean_post_cache($id);
            wc_delete_product_transients($id);
            $terms = wc_get_product_visibility_term_ids();
            if (!empty($terms['outofstock'])) {
                if ($this->quantity((int) $id) > 0) {
                    wp_remove_object_terms($id, (int) $terms['outofstock'], 'product_visibility');
                } else {
                    wp_add_object_terms($id, (int) $terms['outofstock'], 'product_visibility');
                }
            }
            $product = wc_get_product($id);
            if ($product && $product->get_parent_id()) {
                \WC_Product_Variable::sync($product->get_parent_id());
            }
        }
    }
}
