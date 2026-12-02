<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Warehouse;

use OctavaWMS\WooCommerceInventory\Catalogue;
use OctavaWMS\WooCommerceInventory\External\Checkout as ExternalCheckout;
use OctavaWMS\WooCommerceInventory\Storage\StorageException;

/** Read-only suggestions; no reservation, order edit, stock reduction or restock. */
final class PickingList
{
    public function __construct(private readonly Availability $availability)
    {
    }

    public function forReservation(array $demand): array
    {
        $positions = $this->availability->unpickedPositions(array_column($demand, 'product_id'));
        $result = [];
        foreach ($demand as $itemId => $line) {
            $productId = $line['product_id'];
            $positions[$productId] ??= [];
            $result[$itemId] = self::suggest($positions[$productId], $line['quantity']);
        }
        return $result;
    }

    public function forOrder(\WC_Order $order): array
    {
        $remaining = [];
        $result = ['order_id' => $order->get_id(), 'number' => $order->get_order_number(), 'status' => $order->get_status(), 'lines' => [], 'ready' => true];
        $closed = $order->has_status(['completed', 'cancelled', 'failed', 'refunded']);
        foreach ($order->get_items('line_item') as $itemId => $item) {
            $id = (int) ($item->get_variation_id() ?: $item->get_product_id());
            $quantity = max(0.0, (float) $item->get_quantity() - abs((float) $order->get_qty_refunded_for_item($itemId)));
            $line = ['item_id' => (int) $itemId, 'product_id' => $id, 'name' => $item->get_name(), 'sku' => '', 'required' => $quantity, 'suggestions' => [], 'shortage' => $quantity, 'state' => 'unmanaged'];
            if (ExternalCheckout::isTransfer($item)) {
                $line['state'] = $closed ? 'closed' : 'external';
                $line['shortage'] = 0;
                $result['ready'] = false;
                $result['lines'][] = $line;
                continue;
            }
            try {
                $product = Catalogue::product($id);
                $line['name'] = Catalogue::label($product);
                $line['sku'] = $product->get_sku();
                if (!array_key_exists($id, $remaining)) {
                    $remaining[$id] = $this->availability->product($id);
                }
                $stock = &$remaining[$id];
                if ($closed) {
                    $line['state'] = 'closed';
                } elseif ($quantity === 0.0) {
                    $line['state'] = 'nothing';
                } elseif (floor($quantity) !== $quantity) {
                    $line['state'] = 'fractional';
                } elseif ($stock !== null) {
                    if (!$stock['consistent'] || $stock['reserved'] > 0 || $stock['held'] > 0) {
                        $line['state'] = 'review';
                    } else {
                        $plan = self::suggest($stock['positions'], (int) $quantity);
                        $line['suggestions'] = $plan['suggestions'];
                        $line['shortage'] = $plan['shortage'];
                        $line['state'] = $plan['shortage'] > 0 ? 'shortage' : 'ready';
                    }
                }
                unset($stock);
            } catch (StorageException $error) {
                $product = wc_get_product($id);
                if ($product && $product->is_virtual()) {
                    $line['state'] = 'virtual';
                    $line['shortage'] = 0;
                } else {
                    $line['state'] = 'unavailable';
                }
            }
            if (!in_array($line['state'], ['ready', 'nothing', 'virtual'], true)) {
                $result['ready'] = false;
            }
            $result['lines'][] = $line;
        }
        return $result;
    }

    private static function suggest(array &$positions, int $needed): array
    {
        $suggestions = [];
        foreach ($positions as &$position) {
            if ($needed === 0) {
                break;
            }
            if (!$position['pickable'] || $position['quantity'] <= 0) {
                continue;
            }
            $take = min($needed, $position['quantity']);
            $suggestions[] = ['location_id' => $position['id'], 'room' => $position['room'], 'bin' => $position['code'], 'quantity' => $take];
            $position['quantity'] -= $take;
            $needed -= $take;
        }
        unset($position);
        return ['suggestions' => $suggestions, 'shortage' => $needed];
    }
}
