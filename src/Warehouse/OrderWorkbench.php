<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Warehouse;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\External\Checkout as ExternalCheckout;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, StorageException};
use OctavaWMS\WooCommerceInventory\Workflow\{Orders, Projection};

/** Read model only. Never reconciles reservations or saves an order while listing it. */
final class OrderWorkbench
{
    public const FILTERS = ['active', 'review', 'reserved', 'picked', 'awaiting', 'dispatched', 'released', 'external', 'unmanaged', 'all'];

    public function __construct(private readonly Database $db)
    {
    }

    /** Stream candidate IDs in fixed-size keyset batches using indexed metadata. */
    private function candidateBatches(): \Generator
    {
        // WooCommerce tables belong to the site's WordPress connection; the
        // local warehouse tables may use a distinct prefix in isolated tests.
        $prefix = substr((new Projection($this->db))->core('posts'), 0, -5);
        $hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $orders = $prefix . ($hpos ? 'wc_orders' : 'posts');
        $meta = $prefix . ($hpos ? 'wc_orders_meta' : 'postmeta');
        $id = $hpos ? 'id' : 'ID';
        $type = $hpos ? 'type' : 'post_type';
        $status = $hpos ? 'status' : 'post_status';
        $metaId = $hpos ? 'order_id' : 'post_id';
        $workflow = $this->db->table('order_workflows');
        $cursor = 0;
        do {
            $rows = $this->db->rows("SELECT order_id FROM (
                SELECT order_id FROM `$workflow` WHERE order_id>%d
                UNION SELECT `$id` AS order_id FROM `$orders` WHERE `$id`>%d AND `$type`='shop_order' AND `$status` IN ('wc-pending','wc-processing','wc-on-hold')
                UNION SELECT `$metaId` AS order_id FROM `$meta` WHERE `$metaId`>%d AND meta_key='_nalichno_workflow_error' AND meta_value<>''
                ) AS candidates ORDER BY order_id ASC LIMIT 100", [$cursor, $cursor, $cursor]);
            $ids = array_map('intval', array_column($rows, 'order_id'));
            if ($ids !== []) {
                $cursor = end($ids);
                yield $ids;
            }
        } while (count($ids) === 100);
    }

    public function page(string $query = '', string $filter = 'active', int $page = 1): array
    {
        $filter = in_array($filter, self::FILTERS, true) ? $filter : 'active';
        $counts = array_fill_keys(self::FILTERS, 0);
        if (!current_user_can(Permissions::VIEW) || !current_user_can('edit_shop_orders')) {
            return WorkbenchPage::slice([], 1) + ['counts' => $counts, 'filter' => $filter];
        }
        $enabled = array_fill_keys(array_map('intval', array_column($this->db->rows('SELECT product_id FROM `' . $this->db->table('enrollments') . '` WHERE enabled=1'), 'product_id')), true);
        $places = $this->db->table('locations');
        $service = new Orders($this->db, new Commands($this->db));
        $requestedPage = max(1, $page);
        $keep = $requestedPage > intdiv(PHP_INT_MAX, 20) ? PHP_INT_MAX : $requestedPage * 20;
        $matches = 0;
        $best = new \SplPriorityQueue();
        $best->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
        // Hydrate and summarize one candidate batch at a time; do not retain all
        // WooCommerce order objects and their line items throughout the request.
        foreach ($this->candidateBatches() as $chunk) {
            $wanted = array_fill_keys($chunk, true);
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $states = [];
            foreach ($this->db->rows('SELECT * FROM `' . $this->db->table('order_workflows') . "` WHERE order_id IN ($placeholders)", $chunk) as $state) {
                $state['demand'] = json_decode($state['demand'], true, 512, JSON_THROW_ON_ERROR);
                $state['dispatch'] = $state['dispatch'] === null ? null : json_decode($state['dispatch'], true, 512, JSON_THROW_ON_ERROR);
                $states[(int) $state['order_id']] = $state;
            }
            $reservations = $picks = [];
            foreach ($this->db->rows('SELECT order_id,order_item_id,product_id,quantity FROM `' . $this->db->table('reservations') . "` WHERE order_id IN ($placeholders)", $chunk) as $row) {
                $reservations[(int) $row['order_id']][(int) $row['order_item_id']] = (int) $row['quantity'];
            }
            foreach ($this->db->rows('SELECT p.*,l.code,r.code AS room,l.active,r.active AS room_active FROM `' . $this->db->table('picks') . "` p LEFT JOIN `$places` l ON l.id=p.location_id LEFT JOIN `$places` r ON r.id=l.parent_id WHERE p.order_id IN ($placeholders) ORDER BY p.order_id,p.order_item_id,p.location_id", $chunk) as $row) {
                $picks[(int) $row['order_id']][(int) $row['order_item_id']][] = ['path' => ($row['room'] ?? '?') . ' / ' . ($row['code'] ?? '?'), 'quantity' => (int) $row['quantity'], 'active' => (int) $row['active'] === 1 && (int) $row['room_active'] === 1];
            }
            $orders = [];
            $productIds = [];
            foreach (wc_get_orders(['type' => 'shop_order', 'post__in' => $chunk, 'status' => array_keys(wc_get_order_statuses()), 'limit' => 100]) as $order) {
                if (!isset($wanted[$order->get_id()]) || !current_user_can('edit_shop_order', $order->get_id())) continue;
                $orders[$order->get_id()] = $order;
                foreach ($order->get_items('line_item') as $item) {
                    $productIds[] = (int) ($item->get_variation_id() ?: $item->get_product_id());
                }
            }
            $stocks = (new Availability($this->db))->products($productIds);
            $available = (new Projection($this->db))->quantities($productIds);
            foreach ($orders as $id => $order) {
                $row = $this->summarize($order, $states[$id] ?? null, $enabled, $reservations[$id] ?? [], $picks[$id] ?? [], $stocks, $available, $service);
                if (!WorkbenchPage::contains($row['search'], trim($query))) {
                    continue;
                }
                unset($row['search']);
                $counts['all']++;
                $counts[$row['state']]++;
                $active = in_array($row['state'], ['review', 'reserved', 'picked', 'awaiting'], true);
                $counts['active'] += (int) $active;
                if ($filter === 'all' || $filter === $row['state'] || ($filter === 'active' && $active)) {
                    $matches++;
                    // The oldest retained row has highest priority for removal.
                    $best->insert($row, [-$row['created'], -$row['id']]);
                    if ($best->count() > $keep) {
                        $best->extract();
                    }
                }
            }
        }
        $rows = [];
        while (!$best->isEmpty()) {
            $rows[] = $best->extract();
        }
        usort($rows, static fn ($a, $b) => [$b['created'], $b['id']] <=> [$a['created'], $a['id']]);
        $pages = max(1, (int) ceil($matches / 20));
        $actualPage = min($requestedPage, $pages);
        return ['rows' => array_slice($rows, ($actualPage - 1) * 20, 20), 'total' => $matches, 'page' => $actualPage, 'pages' => $pages, 'size' => 20, 'counts' => $counts, 'filter' => $filter];
    }

    private function summarize(\WC_Order $order, ?array $state, array $enabled, array $reserved, array $picks, array $stocks, array $available, Orders $service): array
    {
        $id = $order->get_id();
        $issues = [];
        $error = $order->get_meta('_nalichno_workflow_error', true);
        if (is_string($error) && $error !== '') {
            $issues[] = preg_match('/^[a-z_]+$/D', $error) ? $error : 'workflow_unavailable';
        }
        try {
            $demand = $service->demand($order);
        } catch (StorageException $error) {
            $demand = [];
            $issues[] = $error->getMessage();
        }
        $warehouse = $state['state'] ?? null;
        if (in_array($warehouse, ['reserved', 'picked'], true) && $state['demand'] !== $demand) {
            $issues[] = 'order_changed';
        }
        if (in_array($warehouse, ['reserved', 'picked'], true) && !$order->has_status(['processing', 'on-hold', 'completed'])) {
            $issues[] = 'order_status_mismatch';
        }
        if ($demand !== [] && $order->has_status(['processing', 'on-hold']) && !in_array($warehouse, ['reserved', 'picked', 'dispatched'], true)) {
            $issues[] = 'reservation_missing';
        }
        $pool = [];
        foreach ($order->get_items('line_item') as $itemId => $item) {
            if (ExternalCheckout::isTransfer($item)) {
                continue;
            }
            $pid = (int) ($item->get_variation_id() ?: $item->get_product_id());
            $pool[$pid] = ($pool[$pid] ?? ($available[$pid] ?? 0)) + ($reserved[$itemId] ?? 0);
        }
        $lines = [];
        $managed = $native = $transfer = false;
        $search = [$id, $order->get_order_number()];
        foreach ($order->get_items('line_item') as $itemId => $item) {
            $pid = (int) ($item->get_variation_id() ?: $item->get_product_id());
            $product = wc_get_product($pid);
            $isTransfer = ExternalCheckout::isTransfer($item);
            $isManaged = !$isTransfer && isset($enabled[$pid]);
            $managed = $managed || $isManaged;
            $native = $native || (!$isManaged && !$isTransfer);
            $transfer = $transfer || $isTransfer;
            $quantity = max(0.0, (float) $item->get_quantity() - abs((float) $order->get_qty_refunded_for_item($itemId)));
            if ($warehouse === 'dispatched') {
                $quantity = $state['dispatch']['demand'][$itemId]['quantity'] ?? $quantity;
            }
            $label = $product ? Catalogue::label($product) : wp_strip_all_tags($item->get_name());
            $sku = $product ? $product->get_sku() : '';
            $shortage = $isManaged && $warehouse !== 'dispatched' ? max(0, $quantity - ($pool[$pid] ?? 0)) : 0;
            if (!$isTransfer) {
                $pool[$pid] = max(0, ($pool[$pid] ?? 0) - $quantity);
            }
            if ($isManaged && $warehouse !== 'dispatched') {
                if (!isset($stocks[$pid]) || !$stocks[$pid]['consistent']) {
                    $issues[] = 'stock_mismatch';
                }
                if ($shortage > 0 && !$order->has_status(['cancelled', 'failed', 'refunded'])) {
                    $issues[] = 'reservation_shortage';
                }
                if (in_array($warehouse, ['reserved', 'picked'], true) && (float) ($reserved[$itemId] ?? 0) !== $quantity) {
                    $issues[] = 'reservation_mismatch';
                }
                if ($warehouse === 'picked' && ((float) array_sum(array_column($picks[$itemId] ?? [], 'quantity')) !== $quantity || in_array(false, array_column($picks[$itemId] ?? [], 'active'), true))) {
                    $issues[] = 'picks_need_review';
                }
            }
            $lines[] = ['product_id' => $pid, 'label' => $label, 'sku' => $sku, 'managed' => $isManaged, 'required' => $quantity, 'reserved' => $reserved[$itemId] ?? 0, 'shortage' => $shortage, 'bins' => $picks[$itemId] ?? []];
            if ($isTransfer) {
                $source = $item->get_meta(ExternalCheckout::SOURCE)['code'];
                $lines[array_key_last($lines)]['external_warehouse'] = $source;
                $search[] = $source;
            }
            $search[] = $label . ' ' . $sku;
        }
        $category = $issues !== [] ? 'review' : match ($warehouse) {
            'reserved' => 'reserved', 'picked' => 'picked', 'dispatched' => 'dispatched', 'released' => 'released',
            default => $managed ? 'awaiting' : ($transfer ? 'external' : 'unmanaged'),
        };
        return ['id' => $id, 'number' => $order->get_order_number(), 'created' => $order->get_date_created()?->getTimestamp() ?? 0, 'woo_status' => $order->get_status(), 'state' => $category, 'warehouse_state' => $warehouse, 'issues' => array_values(array_unique($issues)), 'lines' => $lines, 'mixed' => $managed && $native, 'search' => implode(' ', $search)];
    }
}
