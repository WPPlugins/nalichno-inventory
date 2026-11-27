<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Workflow;

use OctavaWMS\WooCommerceInventory\Catalogue;
use OctavaWMS\WooCommerceInventory\External\Checkout as ExternalCheckout;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Hierarchy, Stock, StorageException};

/** Local order transactions. No carrier calls, status-to-dispatch shortcut, or import writes. */
final class Orders
{
    private Projection $projection;

    public function __construct(private readonly Database $db, private readonly Commands $commands)
    {
        $this->projection = new Projection($db);
    }

    public function state(int $order, bool $lock = false): ?array
    {
        $row = $this->db->rows('SELECT * FROM `' . $this->db->table('order_workflows') . '` WHERE order_id=%d' . ($lock ? ' FOR UPDATE' : ''), [$order])[0] ?? null;
        if ($row) {
            $row['version'] = (int) $row['version'];
            $row['demand'] = json_decode($row['demand'], true, 512, JSON_THROW_ON_ERROR);
            $row['dispatch'] = $row['dispatch'] === null ? null : json_decode($row['dispatch'], true, 512, JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    public function demand(\WC_Order $order): array
    {
        $lines = [];
        foreach ($order->get_items('line_item') as $itemId => $item) {
            $pid = (int) ($item->get_variation_id() ?: $item->get_product_id());
            if (ExternalCheckout::isTransfer($item) || !$this->projection->enabled($pid)) {
                continue;
            }
            $qty = max(0.0, (float) $item->get_quantity() - abs((float) $order->get_qty_refunded_for_item($itemId)));
            if (floor($qty) !== $qty || $qty > Stock::MAX_QUANTITY) {
                throw new StorageException('fractional_order_quantity');
            }
            if ($qty > 0) {
                $lines[(int) $itemId] = ['product_id' => $pid, 'quantity' => (int) $qty, 'identity' => \OctavaWMS\WooCommerceInventory\Import\Imports::identity(Catalogue::product($pid))];
            }
        }
        ksort($lines, SORT_NUMERIC);
        return $lines;
    }

    private function run(string $key, int $actor, string $operation, array $payload, callable $change): array
    {
        return $actor === 0 ? $this->commands->runAutomation($key, $operation, $payload, $change) : $this->commands->run($key, $actor, $operation, $payload, $change);
    }

    private function balance(int $pid): array
    {
        $b = $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` WHERE product_id=%d FOR UPDATE', [$pid])[0] ?? null;
        if (!$b || !$this->projection->enabled($pid, true)) {
            throw new StorageException('product_not_enrolled');
        }
        $res = $this->db->rows('SELECT quantity FROM `' . $this->db->table('reservations') . '` WHERE product_id=%d FOR UPDATE', [$pid]);
        $positions = $this->db->rows('SELECT location_id,quantity FROM `' . $this->db->table('positions') . '` WHERE product_id=%d FOR UPDATE', [$pid]);
        $sum = (int) array_sum(array_column($positions, 'quantity'));
        $unallocated = 0;
        foreach ($positions as $position) {
            if ((int) $position['location_id'] === 0) {
                $unallocated = (int) $position['quantity'];
            }
        }
        if ((int) $b['held'] > $unallocated || $sum !== (int) $b['physical'] || array_sum(array_column($res, 'quantity')) !== (int) $b['reserved'] || (int) $b['physical'] < (int) $b['reserved'] + (int) $b['held']) {
            throw new StorageException('stock_mismatch');
        }
        $this->projection->lock($pid);
        return array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $b);
    }

    private function writeBalance(int $pid, int $physical, int $reserved, int $held): void
    {
        Stock::quantity((string) $physical, true);
        if ($physical < $reserved + $held || min($reserved, $held) < 0) {
            throw new StorageException('stock_mismatch');
        }
        $this->db->execute('UPDATE `' . $this->db->table('balances') . '` SET physical=%d,reserved=%d,held=%d,version=version+1,updated_at=%s WHERE product_id=%d', [$physical, $reserved, $held, gmdate('Y-m-d H:i:s'), $pid]);
    }

    private function movement(string $command, int $pid, int $actor, string $kind, int $order, array $details, string $reason): void
    {
        $this->db->execute('INSERT INTO `' . $this->db->table('movements') . '` (command_key,product_id,actor_id,kind,reason,reference,details,created_at) VALUES (%s,%d,%d,%s,%s,%s,%s,%s)', [$command, $pid, $actor, $kind, $reason, ($order > 0 ? 'order:' . $order : 'manual'), json_encode($details, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s')]);
    }

    private function save(int $order, int $version, string $state, array $demand, ?array $dispatch = null): void
    {
        $this->db->execute('UPDATE `' . $this->db->table('order_workflows') . '` SET version=%d,state=%s,demand=%s,dispatch=' . ($dispatch === null ? 'NULL' : '%s') . ',updated_at=%s WHERE order_id=%d', array_merge([$version, $state, json_encode($demand, JSON_THROW_ON_ERROR)], $dispatch === null ? [] : [json_encode($dispatch, JSON_THROW_ON_ERROR)], [gmdate('Y-m-d H:i:s'), $order]));
    }

    /** Reconcile status/edits once; the row version distinguishes reserve-release-reserve cycles. */
    public function synchronize(\WC_Order $order, int $actor = 0): array
    {
        $id = $order->get_id();
        $old = $this->state($id);
        if ($old && $old['state'] === 'dispatched') {
            return ['order_id' => $id, 'state' => 'dispatched', 'version' => $old['version'], 'products' => []];
        }
        $active = $order->has_status(['processing', 'on-hold']) || ($order->has_status('completed') && $old !== null);
        $desired = $active ? $this->demand($order) : [];
        if ($old === null && $desired === []) {
            return ['order_id' => $id, 'state' => 'unmanaged', 'version' => 0, 'products' => []];
        }
        $version = $old['version'] ?? 0;
        $operation = $desired === [] ? 'workflow.release' : 'workflow.reserve';
        $payload = ['order_id' => $id, 'version' => $version, 'status' => $order->get_status(), 'desired' => $desired];
        $key = 'nalichno-order-' . hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $result = $this->run($key, $actor, $operation, $payload, function (string $command) use ($id, $version, $desired, $actor): array {
            $table = $this->db->table('order_workflows');
            $this->db->execute("INSERT INTO `$table` (order_id,version,state,demand,updated_at) VALUES (%d,0,'released','[]',%s) ON DUPLICATE KEY UPDATE order_id=order_id", [$id, gmdate('Y-m-d H:i:s')]);
            $current = $this->state($id, true);
            if ($current['version'] !== $version || $current['state'] === 'dispatched') {
                throw new StorageException('stale_workflow');
            }
            $reservations = $this->db->rows('SELECT * FROM `' . $this->db->table('reservations') . '` WHERE order_id=%d', [$id]);
            $previous = $next = [];
            foreach ($reservations as $line) {
                $previous[(int) $line['product_id']] = ($previous[(int) $line['product_id']] ?? 0) + (int) $line['quantity'];
            }
            foreach ($desired as $line) {
                $next[$line['product_id']] = ($next[$line['product_id']] ?? 0) + $line['quantity'];
            }
            $products = array_values(array_unique(array_merge(array_keys($previous), array_keys($next))));
            sort($products, SORT_NUMERIC);
            $balances = [];
            foreach ($products as $pid) {
                $balances[$pid] = $this->balance($pid);
            }
            foreach ($products as $pid) {
                $increase = ($next[$pid] ?? 0) - ($previous[$pid] ?? 0);
                if ($increase > 0 && $increase > $this->projection->quantity($pid, true) - $this->projection->held($pid, $id)) {
                    throw new StorageException('reservation_shortage');
                }
            }
            $actual = [];
            foreach ($reservations as $line) {
                $actual[(int) $line['order_item_id']] = ['product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity']];
            }
            $expected = array_map(static fn ($line) => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $desired);
            ksort($actual, SORT_NUMERIC);
            if ($current['demand'] === $desired && in_array($current['state'], ['reserved', 'picked', 'released'], true)) {
                if ($actual !== $expected) {
                    throw new StorageException('stock_mismatch');
                }
                foreach ($products as $pid) {
                    $this->projection->releaseHold($id, $pid);
                }
                return ['order_id' => $id, 'state' => $current['state'], 'version' => $version, 'products' => $products];
            }
            $this->db->execute('DELETE FROM `' . $this->db->table('picks') . '` WHERE order_id=%d', [$id]);
            $this->db->execute('DELETE FROM `' . $this->db->table('reservations') . '` WHERE order_id=%d', [$id]);
            foreach ($desired as $item => $line) {
                $this->db->execute('INSERT INTO `' . $this->db->table('reservations') . '` (order_id,order_item_id,product_id,quantity,updated_at) VALUES (%d,%d,%d,%d,%s)', [$id, $item, $line['product_id'], $line['quantity'], gmdate('Y-m-d H:i:s')]);
            }
            foreach ($products as $pid) {
                $b = $balances[$pid];
                $delta = ($next[$pid] ?? 0) - ($previous[$pid] ?? 0);
                if ($delta !== 0) {
                    $this->writeBalance($pid, $b['physical'], $b['reserved'] + $delta, $b['held']);
                    $this->movement($command, $pid, $actor, $delta > 0 ? 'reserve' : 'release', $id, ['quantity' => abs($delta), 'physical_before' => $b['physical'], 'physical_after' => $b['physical'], 'reserved_before' => $b['reserved'], 'reserved_after' => $b['reserved'] + $delta], 'Order reservation reconciliation');
                }
                $this->projection->releaseHold($id, $pid);
                $this->projection->publish($pid);
            }
            $this->save($id, $version + 1, $desired === [] ? 'released' : 'reserved', $desired);
            return ['order_id' => $id, 'state' => $desired === [] ? 'released' : 'reserved', 'version' => $version + 1, 'products' => $products];
        });
        $this->projection->refresh($result['products']);
        return $result;
    }

    private function checkOrder(\WC_Order $order, array $state, int $version): void
    {
        if ($state['version'] !== $version || !in_array($state['state'], ['reserved', 'picked'], true) || !$order->has_status(['processing', 'on-hold', 'completed']) || $state['demand'] !== $this->demand($order)) {
            throw new StorageException('stale_workflow');
        }
        // Every operation for this order first locks its workflow row. Read the
        // per-line snapshot before balance locks; never lock another order's lines
        // ahead of the shared product balance.
        $actual = [];
        foreach ($this->db->rows('SELECT order_item_id,product_id,quantity FROM `' . $this->db->table('reservations') . '` WHERE order_id=%d', [$order->get_id()]) as $line) {
            $actual[(int) $line['order_item_id']] = ['product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity']];
        }
        ksort($actual, SORT_NUMERIC);
        if ($actual !== array_map(static fn ($line) => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $state['demand'])) {
            throw new StorageException('stock_mismatch');
        }
    }

    private function bin(int $id): void
    {
        $l = $this->db->table('locations');
        if ($id <= 0 || $this->db->scalar("SELECT l.id FROM `$l` l JOIN `$l` r ON r.id=l.parent_id WHERE l.id=%d AND l.kind='bin' AND l.active=1 AND r.kind='room' AND r.active=1 FOR UPDATE", [$id]) === null) {
            throw new StorageException('invalid_parent');
        }
    }

    public function picks(int $order): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('picks') . '` WHERE order_id=%d ORDER BY order_item_id,location_id', [$order]);
    }

    public function confirmPicks(\WC_Order $order, int $version, array $picks, string $key, int $actor): array
    {
        if ($actor < 1) {
            throw new StorageException('staff_confirmation_required');
        }
        $id = $order->get_id();
        $result = $this->commands->run($key, $actor, 'workflow.pick', compact('id', 'version', 'picks'), function () use ($order, $id, $version, $picks): array {
            $state = $this->state($id, true);
            if (!$state) {
                throw new StorageException('reservation_required');
            }
            $this->checkOrder($order, $state, $version);
            $products = array_values(array_unique(array_column($state['demand'], 'product_id')));
            sort($products, SORT_NUMERIC);
            foreach ($products as $pid) {
                $this->balance($pid);
            }
            (new Hierarchy($this->db))->lock();
            if (array_diff(array_keys($picks), array_keys($state['demand'])) !== []) {
                throw new StorageException('invalid_pick');
            }
            $totals = [];
            foreach ($state['demand'] as $item => $line) {
                $total = 0;
                foreach (($picks[$item] ?? []) as $location => $quantity) {
                    $qty = Stock::quantity((string) $quantity);
                    $this->bin((int) $location);
                    $total += $qty;
                    $totals[$line['product_id']][(int) $location] = ($totals[$line['product_id']][(int) $location] ?? 0) + $qty;
                }
                if ($total !== $line['quantity']) {
                    throw new StorageException('incomplete_pick');
                }
            }
            foreach ($totals as $pid => $bins) {
                foreach ($bins as $location => $qty) {
                    $position = (int) $this->db->scalar('SELECT quantity FROM `' . $this->db->table('positions') . '` WHERE product_id=%d AND location_id=%d FOR UPDATE', [$pid, $location]);
                    $others = $this->db->rows('SELECT quantity FROM `' . $this->db->table('picks') . '` WHERE product_id=%d AND location_id=%d AND order_id<>%d FOR UPDATE', [$pid, $location, $id]);
                    if ($qty > $position - array_sum(array_column($others, 'quantity'))) {
                        throw new StorageException('pick_shortage');
                    }
                }
            }
            $this->db->execute('DELETE FROM `' . $this->db->table('picks') . '` WHERE order_id=%d', [$id]);
            foreach ($state['demand'] as $item => $line) {
                foreach ($picks[$item] as $location => $qty) {
                    $this->db->execute('INSERT INTO `' . $this->db->table('picks') . '` (order_id,order_item_id,product_id,location_id,quantity) VALUES (%d,%d,%d,%d,%d)', [$id, $item, $line['product_id'], $location, $qty]);
                }
            }
            $this->save($id, $version + 1, 'picked', $state['demand']);
            return ['order_id' => $id, 'state' => 'picked', 'version' => $version + 1];
        });
        return $result;
    }

    public function dispatch(\WC_Order $order, int $version, bool $confirmed, string $key, int $actor): array
    {
        if (!$confirmed || $actor < 1) {
            throw new StorageException('staff_confirmation_required');
        }
        $id = $order->get_id();
        $result = $this->commands->run($key, $actor, 'workflow.dispatch', compact('id', 'version'), function (string $command) use ($order, $id, $version, $actor): array {
            $state = $this->state($id, true);
            if ($state && $state['state'] === 'dispatched') {
                return $state['dispatch'];
            }
            if (!$state || $state['state'] !== 'picked') {
                throw new StorageException('pick_confirmation_required');
            }
            $this->checkOrder($order, $state, $version);
            $totals = [];
            foreach ($state['demand'] as $line) {
                $totals[$line['product_id']] = ($totals[$line['product_id']] ?? 0) + $line['quantity'];
            }
            ksort($totals, SORT_NUMERIC);
            $balances = [];
            foreach ($totals as $pid => $qty) {
                $balances[$pid] = $this->balance($pid);
            }
            (new Hierarchy($this->db))->lock();
            $picks = $this->picks($id);
            $picked = [];
            foreach ($picks as $pick) {
                if (!isset($state['demand'][$pick['order_item_id']]) || $state['demand'][$pick['order_item_id']]['product_id'] !== (int) $pick['product_id']) {
                    throw new StorageException('invalid_pick');
                }
                $this->bin((int) $pick['location_id']);
                $picked[$pick['order_item_id']] = ($picked[$pick['order_item_id']] ?? 0) + (int) $pick['quantity'];
                $n = $this->db->execute('UPDATE `' . $this->db->table('positions') . '` SET quantity=quantity-%d,version=version+1 WHERE product_id=%d AND location_id=%d AND quantity>=%d', [(int) $pick['quantity'], (int) $pick['product_id'], (int) $pick['location_id'], (int) $pick['quantity']]);
                if ($n !== 1) {
                    throw new StorageException('pick_shortage');
                }
            }
            foreach ($state['demand'] as $item => $line) {
                if (($picked[$item] ?? 0) !== $line['quantity']) {
                    throw new StorageException('incomplete_pick');
                }
            }
            $this->db->execute('DELETE FROM `' . $this->db->table('reservations') . '` WHERE order_id=%d', [$id]);
            foreach ($totals as $pid => $qty) {
                $b = $balances[$pid];
                $this->writeBalance($pid, $b['physical'] - $qty, $b['reserved'] - $qty, $b['held']);
                $this->projection->publish($pid);
                $this->movement($command, $pid, $actor, 'dispatch', $id, ['quantity' => $qty, 'physical_before' => $b['physical'], 'physical_after' => $b['physical'] - $qty, 'reserved_before' => $b['reserved'], 'reserved_after' => $b['reserved'] - $qty, 'picks' => $picks], 'Staff confirmed physical dispatch');
            }
            $receipt = ['order_id' => $id, 'version' => $version + 1, 'state' => 'dispatched', 'demand' => $state['demand'], 'picks' => $picks, 'products' => array_keys($totals), 'time' => gmdate('c'), 'actor_id' => $actor];
            $this->db->execute('DELETE FROM `' . $this->db->table('picks') . '` WHERE order_id=%d', [$id]);
            $this->save($id, $version + 1, 'dispatched', $state['demand'], $receipt);
            return $receipt;
        });
        $this->projection->refresh($result['products']);
        return $result;
    }

    /** Receiving/putaway remains available while other units are reserved. */
    public function receive(int $product, int $quantity, int $version, string $reason, string $key, int $actor): array
    {
        Stock::quantity((string) $quantity);
        $this->reason($reason);
        $result = $this->commands->run($key, $actor, 'workflow.receive', compact('product', 'quantity', 'version', 'reason'), function (string $command) use ($product, $quantity, $version, $reason, $actor): array {
            $b = $this->balance($product);
            if ($b['version'] !== $version) {
                throw new StorageException('stale_stock');
            }
            $this->db->execute('INSERT INTO `' . $this->db->table('positions') . '` (product_id,location_id,quantity) VALUES (%d,0,%d) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity),version=version+1', [$product, $quantity]);
            $this->writeBalance($product, $b['physical'] + $quantity, $b['reserved'], $b['held']);
            $this->projection->publish($product);
            $this->movement($command, $product, $actor, 'receive', 0, ['quantity' => $quantity, 'physical_before' => $b['physical'], 'physical_after' => $b['physical'] + $quantity, 'to' => 0], $reason);
            return ['product_id' => $product, 'physical' => $b['physical'] + $quantity, 'version' => $version + 1];
        });
        $this->projection->refresh([$product]);
        return $result;
    }

    private function reason(string $reason): void
    {
        if (trim($reason) === '' || !preg_match('//u', $reason) || preg_match_all('/./us', $reason) > 255 || preg_match('/[\x00-\x1f\x7f<>]/', $reason)) {
            throw new StorageException('invalid_reason');
        }
    }

    public function transfer(int $product, int $from, int $to, int $quantity, int $version, string $reason, string $key, int $actor): array
    {
        Stock::quantity((string) $quantity);
        $this->reason($reason);
        if ($from < 0 || $to < 0 || $from === $to) {
            throw new StorageException('invalid_transfer');
        }
        $result = $this->commands->run($key, $actor, 'workflow.transfer', compact('product', 'from', 'to', 'quantity', 'version', 'reason'), function (string $command) use ($product, $from, $to, $quantity, $version, $reason, $actor): array {
            return $this->transferRows($product, $from, $to, $quantity, $version, $reason, $command, $actor);
        });
        $this->projection->refresh([$product]);
        return $result;
    }

    /** Internal row operation: caller owns the shared command transaction. */
    public function transferRows(int $product, int $from, int $to, int $quantity, int $version, string $reason, string $command, int $actor): array
    {
        $this->commands->assertRunning();
        Stock::quantity((string) $quantity);
        $b = $this->balance($product);
        if ($b['version'] !== $version) {
            throw new StorageException('stale_stock');
        }
        (new Hierarchy($this->db))->lock();
        foreach ([$from, $to] as $location) {
            if ($location > 0) {
                $this->bin($location);
            }
        }
        $available = (int) $this->db->scalar('SELECT quantity FROM `' . $this->db->table('positions') . '` WHERE product_id=%d AND location_id=%d FOR UPDATE', [$product, $from]);
        if ($from === 0) {
            $earmarked = \OctavaWMS\WooCommerceInventory\Replenishment\Unallocated::outstanding($this->db, $product);
            if ($earmarked > 0 && $quantity > $available - $earmarked - $b['held']) throw new StorageException('transfer_putaway_required');
        }
        $picked = $this->db->rows('SELECT quantity FROM `' . $this->db->table('picks') . '` WHERE product_id=%d AND location_id=%d FOR UPDATE', [$product, $from]);
        if ($quantity > $available - ($from === 0 ? $b['held'] : 0) - array_sum(array_column($picked, 'quantity'))) {
            throw new StorageException('pick_shortage');
        }
        $this->db->execute('UPDATE `' . $this->db->table('positions') . '` SET quantity=quantity-%d,version=version+1 WHERE product_id=%d AND location_id=%d', [$quantity, $product, $from]);
        $this->db->execute('INSERT INTO `' . $this->db->table('positions') . '` (product_id,location_id,quantity) VALUES (%d,%d,%d) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity),version=version+1', [$product, $to, $quantity]);
        $p = $this->db->table('positions');
        $l = $this->db->table('locations');
        $rows = $this->db->rows("SELECT p.quantity FROM `$p` p JOIN `$l` l ON l.id=p.location_id AND l.kind='bin' AND l.active=1 JOIN `$l` r ON r.id=l.parent_id AND r.active=1 WHERE p.product_id=%d FOR UPDATE", [$product]);
        if (min($b['physical'] - $b['held'], array_sum(array_column($rows, 'quantity'))) < $b['reserved'] + $this->projection->held($product)) {
            throw new StorageException('reservation_shortage');
        }
        $this->writeBalance($product, $b['physical'], $b['reserved'], $b['held']);
        $this->projection->publish($product);
        $this->movement($command, $product, $actor, 'transfer', 0, ['quantity' => $quantity, 'from' => $from, 'to' => $to, 'physical_before' => $b['physical'], 'physical_after' => $b['physical']], $reason);
        return ['product_id' => $product, 'physical' => $b['physical'], 'version' => $version + 1];
    }

    public function inspectedReturn(int $order, int $version, int $item, int $quantity, int $location, bool $usable, bool $inspected, string $reference, int $actor): array
    {
        Stock::quantity((string) $quantity);
        $reference = trim($reference);
        if (!$inspected || $actor < 1 || $reference === '' || strlen($reference) > 191 || preg_match('/[\x00-\x1f<>]/', $reference)) {
            throw new StorageException('inspection_required');
        }
        $key = 'nalichno-return-' . hash('sha256', $order . ':' . $item . ':' . $reference);
        $result = $this->commands->run($key, $actor, 'workflow.return', compact('order', 'version', 'item', 'quantity', 'location', 'usable', 'reference'), function (string $command) use ($order, $version, $item, $quantity, $location, $usable, $reference, $actor): array {
            $state = $this->state($order, true);
            if (!$state || $state['state'] !== 'dispatched' || $state['version'] !== $version || !isset($state['dispatch']['demand'][$item])) {
                throw new StorageException('stale_workflow');
            }
            $line = $state['dispatch']['demand'][$item];
            $pid = $line['product_id'];
            $b = $this->balance($pid);
            $returns = $this->db->table('return_lines');
            $returned = (int) $this->db->scalar("SELECT quantity FROM `$returns` WHERE order_id=%d AND order_item_id=%d FOR UPDATE", [$order, $item]);
            if ($quantity + $returned > $line['quantity']) {
                throw new StorageException('return_exceeds_dispatch');
            }
            (new Hierarchy($this->db))->lock();
            if ($usable) {
                $this->bin($location);
            } elseif ($location !== 0) {
                throw new StorageException('quarantine_requires_unallocated');
            }
            $this->db->execute('INSERT INTO `' . $this->db->table('positions') . '` (product_id,location_id,quantity) VALUES (%d,%d,%d) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity),version=version+1', [$pid, $location, $quantity]);
            $this->writeBalance($pid, $b['physical'] + $quantity, $b['reserved'], $b['held'] + ($usable ? 0 : $quantity));
            $this->db->execute("INSERT INTO `$returns` (order_id,order_item_id,quantity,updated_at) VALUES (%d,%d,%d,%s) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),version=version+1,updated_at=VALUES(updated_at)", [$order, $item, $returned + $quantity, gmdate('Y-m-d H:i:s')]);
            $this->projection->publish($pid);
            $this->movement($command, $pid, $actor, $usable ? 'return_inspected' : 'return_held', $order, ['quantity' => $quantity, 'item_id' => $item, 'location_id' => $location, 'inspection' => $reference, 'physical_before' => $b['physical'], 'physical_after' => $b['physical'] + $quantity, 'held_after' => $b['held'] + ($usable ? 0 : $quantity)], 'Inspected return: ' . substr($reference, 0, 200));
            $this->save($order, $version + 1, 'dispatched', $state['demand'], $state['dispatch']);
            return ['order_id' => $order, 'version' => $version + 1, 'quantity' => $quantity, 'usable' => $usable, 'products' => [$pid]];
        });
        $this->projection->refresh($result['products']);
        return $result;
    }
}
