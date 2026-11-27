<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory;

use OctavaWMS\WooCommerceInventory\Storage\StorageException;

final class Catalogue
{
    public static function product(int $id): \WC_Product
    {
        $product = $id > 0 ? wc_get_product($id) : false;
        if (!$product || !in_array($product->get_type(), ['simple', 'variation'], true)
            || in_array($product->get_status(), ['trash', 'auto-draft'], true) || $product->is_virtual()) {
            throw new StorageException('invalid_product');
        }
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if (!$parent || $parent->get_status() === 'trash' || in_array('', $product->get_attributes(), true)) {
                throw new StorageException('invalid_product');
            }
        }
        return $product;
    }

    public static function label(\WC_Product $product): string
    {
        $label = $product->get_name();
        if ($product->is_type('variation')) {
            $label .= ' — ' . wc_get_formatted_variation($product, true, true, false);
        }
        return wp_strip_all_tags($label . ' | SKU: ' . ($product->get_sku() ?: '—') . ' | ID: ' . $product->get_id());
    }

    public static function search(string $query): array
    {
        $query = trim($query);
        if ($query === '' || strlen($query) > 200) {
            return [];
        }
        $ids = \WC_Data_Store::load('product')->search_products($query, '', true, false, 30);
        $exact = wc_get_product_id_by_sku($query);
        $ids = array_unique(array_merge(ctype_digit($query) ? [(int) $query] : [], $exact ? [$exact] : [], $ids));
        $products = [];
        foreach ($ids as $id) {
            try {
                $products[] = self::product((int) $id);
            } catch (StorageException $error) {
                // Variable parents are not stock items: select the precise variation.
            }
        }
        return $products;
    }
}
