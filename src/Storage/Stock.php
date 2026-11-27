<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

use OctavaWMS\WooCommerceInventory\Catalogue;

final class Stock
{
    public const MAX_QUANTITY = 1000000000;

    public function __construct(private readonly Database $db, private readonly Commands $commands)
    {
    }

    public static function quantity(string $value, bool $allowZero = false): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value)
            || (int) $value > self::MAX_QUANTITY || (!$allowZero && (int) $value === 0)) {
            throw new StorageException('invalid_quantity');
        }
        return (int) $value;
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || !preg_match('//u', $reason) || preg_match_all('/./us', $reason) > 255
            || preg_match('/[\x00-\x1f\x7f<>]/', $reason)) {
            throw new StorageException('invalid_reason');
        }
        return $reason;
    }

    public function balance(int $product): ?array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` WHERE product_id=%d', [$product])[0] ?? null;
    }

    public function listing(int $page = 1): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` ORDER BY product_id LIMIT 30 OFFSET %d', [(max(1, min(100000, $page)) - 1) * 30]);
    }

    public function positions(int $product): array
    {
        return $this->db->rows('SELECT p.*,l.code,l.active,r.code AS room_code FROM `' . $this->db->table('positions') . '` p LEFT JOIN `'
            . $this->db->table('locations') . '` l ON l.id=p.location_id LEFT JOIN `' . $this->db->table('locations') . '` r ON r.id=l.parent_id WHERE p.product_id=%d ORDER BY p.location_id', [$product]);
    }

    public function history(int $product, int $page = 1): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('movements') . '` WHERE product_id=%d ORDER BY id DESC LIMIT 30 OFFSET %d', [$product, (max(1, min(100000, $page)) - 1) * 30]);
    }

    public function open(int $product, int $quantity, string $reason, string $key, int $actor): array
    {
        self::quantity((string) $quantity, true);
        $reason = self::reason($reason);
        return $this->commands->run($key, $actor, 'stock.open', compact('product', 'quantity', 'reason'), function (string $command) use ($product, $quantity, $reason, $actor): array {
            $item = Catalogue::product($product);
            $table = $this->db->table('balances');
            if ($this->db->rows("SELECT product_id FROM `$table` WHERE product_id=%d FOR UPDATE", [$product]) !== []) {
                throw new StorageException('opening_exists');
            }
            $this->db->execute("INSERT INTO `$table` (product_id,physical,updated_at) VALUES (%d,%d,%s)", [$product, $quantity, gmdate('Y-m-d H:i:s')]);
            $this->setPosition($product, 0, $quantity);
            $this->movement($command, $product, $actor, 'opening', $reason, [
                'quantity' => $quantity, 'from' => null, 'to' => 0,
                'physical_before' => 0, 'physical_after' => $quantity,
                'product_label' => Catalogue::label($item),
            ]);
            $this->assertTotal($product, $quantity);
            return ['product_id' => $product, 'physical' => $quantity, 'version' => 1];
        });
    }

    public function receive(int $product, int $quantity, int $version, string $reason, string $key, int $actor): array
    {
        if (function_exists('wc_get_product') && (new \OctavaWMS\WooCommerceInventory\Workflow\Projection($this->db))->enabled($product)) {
            return (new \OctavaWMS\WooCommerceInventory\Workflow\Orders($this->db, $this->commands))->receive($product, $quantity, $version, $reason, $key, $actor);
        }
        self::quantity((string) $quantity);
        $reason = self::reason($reason);
        return $this->commands->run($key, $actor, 'stock.receive', compact('product', 'quantity', 'version', 'reason'), function (string $command) use ($product, $quantity, $version, $reason, $actor): array {
            Catalogue::product($product);
            $balance = $this->lockBalance($product, $version);
            $physical = (int) $balance['physical'] + $quantity;
            self::quantity((string) $physical, true);
            $current = $this->positionQuantity($product, 0);
            $this->setPosition($product, 0, $current + $quantity);
            $this->writeBalance($product, $physical);
            $this->movement($command, $product, $actor, 'receive', $reason, [
                'quantity' => $quantity, 'from' => null, 'to' => 0,
                'physical_before' => (int) $balance['physical'], 'physical_after' => $physical,
            ]);
            $this->assertTotal($product, $physical);
            return ['product_id' => $product, 'physical' => $physical, 'version' => $version + 1];
        });
    }

    /** Internal supplier receipt: the caller owns the command, guards and projection. */
    public function receiveRows(int $product,int $quantity,string $reference,string $command,int $actor):array
    {
        $this->commands->assertRunning();self::quantity((string)$quantity);Catalogue::product($product);
        $table=$this->db->table('balances');
        $this->db->execute("INSERT INTO `$table` (product_id,physical,updated_at) VALUES (%d,0,%s) ON DUPLICATE KEY UPDATE product_id=product_id",[$product,gmdate('Y-m-d H:i:s')]);
        $b=$this->db->rows("SELECT * FROM `$table` WHERE product_id=%d FOR UPDATE",[$product])[0];
        $positions=$this->db->rows('SELECT * FROM `'.$this->db->table('positions').'` WHERE product_id=%d FOR UPDATE',[$product]);
        $reservations=$this->db->rows('SELECT quantity FROM `'.$this->db->table('reservations').'` WHERE product_id=%d FOR UPDATE',[$product]);
        $unallocated=0;foreach($positions as$p)if((int)$p['location_id']===0)$unallocated=(int)$p['quantity'];
        if((int)array_sum(array_column($positions,'quantity'))!==(int)$b['physical']||(int)array_sum(array_column($reservations,'quantity'))!==(int)$b['reserved']||(int)$b['held']>$unallocated||(int)$b['physical']<(int)$b['held']+(int)$b['reserved'])throw new StorageException('stock_mismatch');
        $next=(int)$b['physical']+$quantity;self::quantity((string)$next,true);
        $this->setPosition($product,0,$unallocated+$quantity);$this->writeBalance($product,$next);
        $this->movement($command,$product,$actor,'purchase_receive','Purchase receipt: '.substr($reference,0,180),['quantity'=>$quantity,'from'=>null,'to'=>0,'reference'=>$reference,'physical_before'=>(int)$b['physical'],'physical_after'=>$next]);
        return ['physical'=>$next,'version'=>(int)$b['version']+1];
    }

    public function transfer(int $product, int $from, int $to, int $quantity, int $version, string $reason, string $key, int $actor): array
    {
        if (function_exists('wc_get_product') && (new \OctavaWMS\WooCommerceInventory\Workflow\Projection($this->db))->enabled($product)) {
            return (new \OctavaWMS\WooCommerceInventory\Workflow\Orders($this->db, $this->commands))->transfer($product, $from, $to, $quantity, $version, $reason, $key, $actor);
        }
        self::quantity((string) $quantity);
        $reason = self::reason($reason);
        if ($from < 0 || $to < 0 || $from === $to) {
            throw new StorageException('invalid_transfer');
        }
        return $this->commands->run($key, $actor, 'stock.transfer', compact('product', 'from', 'to', 'quantity', 'version', 'reason'), function (string $command) use ($product, $from, $to, $quantity, $version, $reason, $actor): array {
            return $this->transferRows($product, $from, $to, $quantity, $version, $reason, $command, $actor);
        });
    }

    /** Internal row operation: caller owns the shared command transaction. */
    public function transferRows(int $product, int $from, int $to, int $quantity, int $version, string $reason, string $command, int $actor): array
    {
        $this->commands->assertRunning();
        self::quantity((string) $quantity);
        Catalogue::product($product);
        $balance = $this->lockBalance($product, $version);
        (new Hierarchy($this->db))->lock();
        // Lock locations in stable order, sharing the archive guard's lock.
        $ids = [$from, $to];
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            if ($id === 0) {
                continue;
            }
            $table = $this->db->table('locations');
            $location = $this->db->rows("SELECT l.active,l.kind,p.active AS parent_active,p.kind AS parent_kind FROM `$table` l LEFT JOIN `$table` p ON p.id=l.parent_id WHERE l.id=%d FOR UPDATE", [$id]);
            if ($location === [] || $location[0]['kind'] !== 'bin' || $location[0]['parent_kind'] !== 'room'
                || ($id === $to && ((int) $location[0]['active'] !== 1 || (int) $location[0]['parent_active'] !== 1))) {
                throw new StorageException('inactive_location');
            }
        }
        $available = $this->positionQuantity($product, $from);
        if ($from === 0) {
            $earmarked = \OctavaWMS\WooCommerceInventory\Replenishment\Unallocated::outstanding($this->db, $product);
            if ($earmarked > 0 && $quantity > $available - $earmarked) throw new StorageException('transfer_putaway_required');
        }
        if ($available < $quantity) {
            throw new StorageException('insufficient_position');
        }
        $this->setPosition($product, $from, $available - $quantity);
        $this->setPosition($product, $to, $this->positionQuantity($product, $to) + $quantity);
        $physical = (int) $balance['physical'];
        $this->writeBalance($product, $physical);
        $this->movement($command, $product, $actor, 'transfer', $reason, [
            'quantity' => $quantity, 'from' => $from, 'to' => $to,
            'physical_before' => $physical, 'physical_after' => $physical,
        ]);
        $this->assertTotal($product, $physical);
        return ['product_id' => $product, 'physical' => $physical, 'version' => $version + 1];
    }

    private function lockBalance(int $product, int $version): array
    {
        $balance = $this->db->rows('SELECT * FROM `' . $this->db->table('balances') . '` WHERE product_id=%d FOR UPDATE', [$product])[0] ?? null;
        if (!$balance || $version < 1 || (int) $balance['version'] !== $version) {
            throw new StorageException('stale_stock');
        }
        if ((int) $balance['reserved'] !== 0 || (int) $balance['held'] !== 0) {
            throw new StorageException('stock_workflow_required');
        }
        $this->assertTotal($product, (int) $balance['physical']);
        return $balance;
    }

    private function assertTotal(int $product, int $physical): void
    {
        $total = (int) $this->db->scalar('SELECT COALESCE(SUM(quantity),0) FROM `' . $this->db->table('positions') . '` WHERE product_id=%d', [$product]);
        if ($total !== $physical) {
            throw new StorageException('stock_mismatch');
        }
    }

    private function positionQuantity(int $product, int $location): int
    {
        return (int) $this->db->scalar('SELECT quantity FROM `' . $this->db->table('positions') . '` WHERE product_id=%d AND location_id=%d', [$product, $location]);
    }

    private function setPosition(int $product, int $location, int $quantity): void
    {
        $this->db->execute('INSERT INTO `' . $this->db->table('positions') . '` (product_id,location_id,quantity) VALUES (%d,%d,%d) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),version=version+1', [$product, $location, $quantity]);
    }

    private function writeBalance(int $product, int $quantity): void
    {
        $this->db->execute('UPDATE `' . $this->db->table('balances') . '` SET physical=%d,version=version+1,updated_at=%s WHERE product_id=%d', [$quantity, gmdate('Y-m-d H:i:s'), $product]);
    }

    private function movement(string $command, int $product, int $actor, string $kind, string $reason, array $details): void
    {
        // Append only. Corrections must use a new command and movement.
        $this->db->execute('INSERT INTO `' . $this->db->table('movements') . '` (command_key,product_id,actor_id,kind,reason,reference,details,created_at) VALUES (%s,%d,%d,%s,%s,%s,%s,%s)', [
            $command, $product, $actor, $kind, $reason, 'manual:' . $command, json_encode($details, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'),
        ]);
    }
}
