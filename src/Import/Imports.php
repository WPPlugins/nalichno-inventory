<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Import;

use OctavaWMS\WooCommerceInventory\Catalogue;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Hierarchy, Stock, StorageException};

/** Raw workbook evidence + revisioned decisions + atomic per-product openings. */
final class Imports
{
    public function __construct(private readonly Database $db, private readonly Commands $commands)
    {
    }

    public function listing(): array
    {
        return $this->db->rows('SELECT id,source_hash,status,actor_id,created_at,updated_at FROM `' . $this->db->table('imports') . '` ORDER BY id DESC LIMIT 30');
    }

    public function get(int $id, bool $lock = false): array
    {
        $row = $this->db->rows('SELECT * FROM `' . $this->db->table('imports') . '` WHERE id=%d' . ($lock ? ' FOR UPDATE' : ''), [$id])[0] ?? null;
        if (!$row) {
            throw new StorageException('import_missing');
        }
        $row['review'] = json_decode($row['review'], true, 512, JSON_THROW_ON_ERROR);
        return $row;
    }

    public static function identity(\WC_Product $product): string
    {
        return hash('sha256', json_encode([$product->get_id(), $product->get_type(), $product->get_parent_id(), $product->get_name(), $product->get_sku(), $product->get_status(), $product->get_attributes()], JSON_THROW_ON_ERROR));
    }

    public static function wooStock(\WC_Product $product): string
    {
        $ownerId = $product->get_stock_managed_by_id();
        $owner = $ownerId !== $product->get_id() ? wc_get_product($ownerId) : $product;
        return hash('sha256', json_encode([$product->get_id(), $ownerId, $owner ? [$owner->get_manage_stock('edit'), $owner->get_stock_quantity('edit'), $owner->get_stock_status('edit'), $owner->get_backorders('edit')] : null], JSON_THROW_ON_ERROR));
    }

    /** Optional analyst/SKU matching bridge. Proposals always remain pending. */
    public function propose(int $id, int $version, string $sourceHash, array $proposals, string $key, int $actor): array
    {
        if (count($proposals) > XlsxReader::MAX_ROWS) {
            throw new StorageException('invalid_review');
        }
        return $this->commands->run($key, $actor, 'import.propose', compact('id', 'version', 'sourceHash', 'proposals'), function () use ($id, $version, $sourceHash, $proposals, $actor): array {
            $import = $this->get($id, true);
            $review = $import['review'];
            $this->revision($review, $version);
            if (!hash_equals($import['source_hash'], $sourceHash) || $review['posted'] !== []) {
                throw new StorageException('invalid_review');
            }
            foreach ($proposals as $row => $proposal) {
                $before = $review['decisions'][$row] ?? null;
                $ids = $proposal['candidates'] ?? [];
                $selected = $proposal['product_id'] ?? 0;
                $note = $proposal['note'] ?? '';
                if (!$before || $before['state'] !== 'pending' || !is_array($ids) || count($ids) > 30 || !is_int($selected) || $selected < 0 || !is_string($note) || strlen($note) > 2000 || !preg_match('//u', $note)) {
                    throw new StorageException('invalid_review');
                }
                foreach ($ids as $candidate) {
                    if (!is_int($candidate)) {
                        throw new StorageException('invalid_review');
                    }
                    Catalogue::product($candidate);
                }
                if ($selected > 0 && !in_array($selected, $ids, true)) {
                    throw new StorageException('invalid_review');
                }
                $after = $before;
                $after['product_id'] = $selected;
                $after['candidates'] = array_values(array_unique($ids));
                $after['proposal_note'] = $note;
                $review['decisions'][$row] = $after;
                $review['history'][] = ['actor' => $actor, 'time' => gmdate('c'), 'row' => (int) $row, 'before' => $before, 'after' => $after, 'proposal_only' => true];
            }
            $review['version']++;
            $this->save($id, $review);
            return ['id' => $id, 'version' => $review['version']];
        });
    }

    public function upload(string $path, string $key, int $actor): array
    {
        $book = (new XlsxReader())->read($path);
        return $this->commands->run($key, $actor, 'import.preview', ['source_hash' => $book['sha256']], function () use ($book, $actor): array {
            $table = $this->db->table('imports');
            $existing = $this->db->scalar("SELECT id FROM `$table` WHERE source_hash=%s FOR UPDATE", [$book['sha256']]);
            if ($existing !== null) {
                return ['id' => (int) $existing];
            }
            $decisions = [];
            foreach ($book['rows'] as $row) {
                $matches = Catalogue::search(trim($row['cells'][1]));
                $candidates = array_map(static fn ($p) => $p->get_id(), $matches);
                $exact = array_values(array_filter($matches, static fn ($p) => strcasecmp($p->get_sku(), trim($row['cells'][1])) === 0 || strcasecmp($p->get_name(), trim($row['cells'][1])) === 0));
                $product = count($exact) === 1 ? $exact[0]->get_id() : 0;
                $location = $this->db->scalar('SELECT id FROM `' . $this->db->table('locations') . "` WHERE code=%s AND kind='bin'", [$row['cells'][0]]);
                $decisions[$row['row']] = ['state' => 'pending', 'product_id' => $product, 'location_id' => (int) $location, 'quantity' => preg_match('/^(0|[1-9][0-9]{0,9})$/D', $row['cells'][4]) ? $row['cells'][4] : '', 'candidates' => $candidates, 'condition_ok' => false, 'note' => '', 'identity' => null];
            }
            $review = ['version' => 1, 'source' => $book, 'decisions' => $decisions, 'posted' => [], 'history' => []];
            $time = gmdate('Y-m-d H:i:s');
            $this->db->execute("INSERT INTO `$table` (source_hash,status,actor_id,review,created_at,updated_at) VALUES (%s,'review',%d,%s,%s,%s)", [$book['sha256'], $actor, json_encode($review, JSON_THROW_ON_ERROR), $time, $time]);
            return ['id' => (int) $this->db->scalar('SELECT LAST_INSERT_ID()')];
        });
    }

    public function reviewRow(int $id, int $version, int $row, string $state, int $product, int $location, string $quantity, bool $condition, string $note, string $key, int $actor): array
    {
        if (!in_array($state, ['pending', 'approved', 'excluded'], true) || strlen($note) > 500 || !preg_match('//u', $note)) {
            throw new StorageException('invalid_review');
        }
        $payload = compact('id', 'version', 'row', 'state', 'product', 'location', 'quantity', 'condition', 'note');
        return $this->commands->run($key, $actor, 'import.review', $payload, function () use ($payload, $actor): array {
            extract($payload, EXTR_SKIP);
            $import = $this->get($id, true);
            $review = $import['review'];
            $this->revision($review, $version);
            $before = $review['decisions'][$row] ?? null;
            if (!$before) {
                throw new StorageException('invalid_review');
            }
            foreach ([$before['product_id'], $product] as $pid) {
                if (isset($review['posted'][$pid])) {
                    throw new StorageException('import_posted');
                }
            }
            $identity = null;
            if ($product > 0) {
                $identity = self::identity(Catalogue::product($product));
            }
            if ($state === 'approved') {
                if ($product < 1 || !$condition || trim($note) === '') {
                    throw new StorageException('review_confirmation');
                }
                Stock::quantity($quantity, true);
                (new Hierarchy($this->db))->lock();
                $this->bin($location);
            }
            $after = ['state' => $state, 'product_id' => $product, 'location_id' => $location, 'quantity' => $quantity, 'candidates' => $product > 0 ? [$product] : $before['candidates'], 'condition_ok' => $condition, 'note' => trim($note), 'identity' => $identity];
            $review['decisions'][$row] = $after;
            $review['history'][] = ['actor' => $actor, 'time' => gmdate('c'), 'row' => $row, 'before' => $before, 'after' => $after];
            $review['version']++;
            $this->save($id, $review);
            return ['id' => $id, 'version' => $review['version']];
        });
    }

    public function postProduct(int $id, int $version, int $product, string $countReference, string $wooFingerprint, bool $confirmed, string $key, int $actor): array
    {
        if (!$confirmed || trim($countReference) === '' || strlen($countReference) > 255 || !preg_match('//u', $countReference)) {
            throw new StorageException('review_confirmation');
        }
        $payload = compact('id', 'version', 'product', 'countReference', 'wooFingerprint', 'confirmed');
        return $this->commands->run($key, $actor, 'import.opening', $payload, function (string $command) use ($payload, $actor): array {
            extract($payload, EXTR_SKIP);
            $import = $this->get($id, true);
            $review = $import['review'];
            if (isset($review['posted'][$product])) {
                return $review['posted'][$product]['result'];
            }
            $this->revision($review, $version);
            $item = Catalogue::product($product);
            if (!hash_equals(self::wooStock($item), $wooFingerprint)) {
                throw new StorageException('woo_stock_changed');
            }
            $rows = $allocations = [];
            $total = 0;
            foreach ($review['decisions'] as $number => $decision) {
                if ($decision['state'] === 'pending' && ($decision['product_id'] === $product || in_array($product, $decision['candidates'], true))) {
                    throw new StorageException('incomplete_product');
                }
                if ($decision['state'] !== 'approved' || $decision['product_id'] !== $product) {
                    continue;
                }
                if (!$decision['condition_ok'] || !hash_equals(self::identity($item), (string) $decision['identity'])) {
                    throw new StorageException('catalogue_changed');
                }
                $quantity = Stock::quantity($decision['quantity'], true);
                $total += $quantity;
                Stock::quantity((string) $total, true);
                $rows[] = (int) $number;
                $allocations[$decision['location_id']] = ($allocations[$decision['location_id']] ?? 0) + $quantity;
            }
            if ($rows === []) {
                throw new StorageException('incomplete_product');
            }
            $balances = $this->db->table('balances');
            if ($this->db->scalar("SELECT product_id FROM `$balances` WHERE product_id=%d FOR UPDATE", [$product]) !== null) {
                throw new StorageException('opening_exists');
            }
            $time = gmdate('Y-m-d H:i:s');
            $this->db->execute("INSERT INTO `$balances` (product_id,physical,updated_at) VALUES (%d,%d,%s)", [$product, $total, $time]);
            (new Hierarchy($this->db))->lock();
            ksort($allocations, SORT_NUMERIC);
            foreach ($allocations as $location => $quantity) {
                $this->bin((int) $location);
                $this->db->execute('INSERT INTO `' . $this->db->table('positions') . '` (product_id,location_id,quantity) VALUES (%d,%d,%d)', [$product, (int) $location, $quantity]);
            }
            $details = ['quantity' => $total, 'physical_before' => 0, 'physical_after' => $total, 'product_label' => Catalogue::label($item), 'source_hash' => $import['source_hash'], 'sheet' => $review['source']['sheet'], 'rows' => $rows, 'allocations' => $allocations, 'count_reconciliation' => $countReference, 'review_version' => $version, 'woo_stock_fingerprint' => $wooFingerprint];
            $this->db->execute('INSERT INTO `' . $this->db->table('movements') . '` (command_key,product_id,actor_id,kind,reason,reference,details,created_at) VALUES (%s,%d,%d,\'opening\',%s,%s,%s,%s)', [$command, $product, $actor, $countReference, 'import:' . $import['source_hash'], json_encode($details, JSON_THROW_ON_ERROR), $time]);
            $result = ['product_id' => $product, 'physical' => $total, 'allocations' => $allocations, 'rows' => $rows];
            $review['posted'][$product] = ['actor' => $actor, 'time' => gmdate('c'), 'result' => $result];
            $review['version']++;
            $this->save($id, $review);
            return $result;
        });
    }

    private function revision(array $review, int $expected): void
    {
        if ($expected < 1 || ($review['version'] ?? null) !== $expected) {
            throw new StorageException('stale_import');
        }
    }

    private function bin(int $id): void
    {
        $table = $this->db->table('locations');
        $valid = $this->db->scalar("SELECT b.id FROM `$table` b JOIN `$table` r ON r.id=b.parent_id WHERE b.id=%d AND b.kind='bin' AND b.active=1 AND r.kind='room' AND r.parent_id IS NULL AND r.active=1 FOR UPDATE", [$id]);
        if ($valid === null) {
            throw new StorageException('invalid_parent');
        }
    }

    private function save(int $id, array $review): void
    {
        $pending = array_filter($review['decisions'], static fn ($d) => $d['state'] === 'pending' || ($d['state'] === 'approved' && !isset($review['posted'][$d['product_id']])));
        $status = $pending === [] ? ($review['posted'] === [] ? 'reviewed' : 'posted') : ($review['posted'] === [] ? 'review' : 'partial');
        $this->db->execute('UPDATE `' . $this->db->table('imports') . '` SET review=%s,status=%s,updated_at=%s WHERE id=%d', [json_encode($review, JSON_THROW_ON_ERROR), $status, gmdate('Y-m-d H:i:s'), $id]);
    }
}
