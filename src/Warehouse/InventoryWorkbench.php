<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Warehouse;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\Storage\Database;
use OctavaWMS\WooCommerceInventory\Workflow\Projection;

final class InventoryWorkbench
{
    public const FILTERS = ['all', 'enrolled', 'native', 'review', 'unallocated'];

    public function __construct(private readonly Database $db)
    {
    }

    public function page(string $query = '', string $filter = 'all', int $page = 1): array
    {
        $filter = in_array($filter, self::FILTERS, true) ? $filter : 'all';
        $counts = array_fill_keys(self::FILTERS, 0);
        $totals = array_fill_keys(['physical', 'reserved', 'held', 'sellable', 'unallocated'], 0);
        if (!current_user_can(Permissions::VIEW)) {
            return WorkbenchPage::slice([], 1) + ['counts' => $counts, 'totals' => $totals, 'enabled' => 0, 'filter' => $filter];
        }
        $ids = array_map('intval', array_column($this->db->rows('SELECT product_id FROM `' . $this->db->table('balances') . '` ORDER BY product_id'), 'product_id'));
        $enabled = array_fill_keys(array_map('intval', array_column($this->db->rows('SELECT product_id FROM `' . $this->db->table('enrollments') . '` WHERE enabled=1'), 'product_id')), true);
        $stocks = (new Availability($this->db))->products($ids);
        $sellable = (new Projection($this->db))->quantities($ids);
        $rows = [];
        foreach ($stocks as $id => $stock) {
            $product = wc_get_product($id);
            $label = $product ? Catalogue::label($product) : '#' . $id;
            if (!WorkbenchPage::contains($label, trim($query))) {
                continue;
            }
            $unallocated = array_sum(array_column(array_filter($stock['positions'], static fn ($p) => $p['id'] === 0), 'quantity'));
            $review = !$stock['consistent'] || !$product || $stock['held'] > 0 || ($product && ($product->get_meta('_nalichno_identity_pending') === 'yes' || $product->get_meta('_nalichno_condition_group') === 'damaged')); 
            $row = $stock + ['label' => $label, 'sku' => $product ? $product->get_sku() : '', 'enrolled' => isset($enabled[$id]), 'unallocated' => $unallocated, 'review' => $review];
            $row['sellable'] = $sellable[$id] ?? 0;
            $counts['all']++;
            $counts[$row['enrolled'] ? 'enrolled' : 'native']++;
            $counts['review'] += (int) $review;
            $counts['unallocated'] += (int) ($unallocated > 0);
            if ($filter === 'all' || ($filter === 'enrolled' && $row['enrolled']) || ($filter === 'native' && !$row['enrolled']) || ($filter === 'review' && $review) || ($filter === 'unallocated' && $unallocated > 0)) {
                $rows[] = $row;
                foreach ($totals as $key => $value) {
                    $totals[$key] += $row[$key];
                }
            }
        }
        return WorkbenchPage::slice($rows, $page) + ['counts' => $counts, 'totals' => $totals, 'enabled' => count($enabled), 'filter' => $filter];
    }
}
