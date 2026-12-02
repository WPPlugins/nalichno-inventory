<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Warehouse;

use OctavaWMS\WooCommerceInventory\Storage\Database;

/** A single database snapshot of a WooCommerce stock item's local balance/bins. */
final class Availability
{
    public function __construct(private readonly Database $db)
    {
    }

    public function product(int $id): ?array
    {
        return $this->products([$id])[$id] ?? null;
    }

    /** Batched read projection for staff workspaces; never changes stock. */
    public function products(array $ids): array
    {
        return $this->load($ids, false);
    }

    /** Current bin quantities after subtracting units already confirmed for picks. */
    public function unpickedPositions(array $ids): array
    {
        $positions = [];
        foreach ($this->load($ids, true) as $id => $stock) {
            if ($stock['consistent']) {
                $positions[$id] = $stock['positions'];
            }
        }
        return $positions;
    }

    private function load(array $ids, bool $subtractPicks): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        $result = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($this->read($chunk, $subtractPicks) as $id => $stock) {
                $result[$id] = $stock;
            }
        }
        return $result;
    }

    private function read(array $ids, bool $subtractPicks): array
    {
        $balances = $this->db->table('balances');
        $positions = $this->db->table('positions');
        $locations = $this->db->table('locations');
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $pickedQuantity = '';
        if ($subtractPicks) {
            $picks = $this->db->table('picks');
            $pickedQuantity = ", (SELECT SUM(k.quantity) FROM `$picks` k WHERE k.product_id=p.product_id AND k.location_id=p.location_id) AS picked_quantity";
        }
        $rows = $this->db->rows("SELECT b.*,p.location_id,p.quantity,l.code,l.kind,l.active,r.code AS room_code,r.kind AS room_kind,r.active AS room_active$pickedQuantity
            FROM `$balances` b LEFT JOIN `$positions` p ON p.product_id=b.product_id
            LEFT JOIN `$locations` l ON l.id=p.location_id LEFT JOIN `$locations` r ON r.id=l.parent_id
            WHERE b.product_id IN ($placeholders) ORDER BY b.product_id,r.code,l.code,p.location_id", $ids);
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['product_id']][] = $row;
        }
        return array_map([$this, 'summary'], $groups);
    }

    private function summary(array $rows): array
    {
        $first = $rows[0];
        $result = ['product_id' => (int) $first['product_id'], 'physical' => (int) $first['physical'], 'reserved' => (int) $first['reserved'], 'held' => (int) $first['held'], 'version' => (int) $first['version'], 'positions' => []];
        $result['sellable'] = max(0, $result['physical'] - $result['reserved'] - $result['held']);
        $total = 0;
        foreach ($rows as $row) {
            if ($row['location_id'] === null) {
                continue;
            }
            $location = (int) $row['location_id'];
            $quantity = (int) $row['quantity'];
            $total += $quantity;
            $result['positions'][] = ['id' => $location, 'code' => $row['code'], 'room' => $row['room_code'], 'quantity' => max(0, $quantity - (int) ($row['picked_quantity'] ?? 0)),
                'pickable' => $location > 0 && $row['kind'] === 'bin' && (int) $row['active'] === 1 && $row['room_kind'] === 'room' && (int) $row['room_active'] === 1];
        }
        $result['consistent'] = $total === $result['physical'];
        return $result;
    }
}
