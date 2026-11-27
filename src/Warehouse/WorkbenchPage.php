<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Warehouse;

/** In-memory filtering precedes pagination, so no matching work is lost at a page boundary. */
final class WorkbenchPage
{
    public static function contains(string $text, string $query): bool
    {
        return $query === '' || (function_exists('mb_stripos') ? mb_stripos($text, $query, 0, 'UTF-8') !== false : stripos($text, $query) !== false);
    }

    public static function slice(array $rows, int $page, int $size = 20): array
    {
        $size = max(1, min(50, $size));
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $size));
        $page = max(1, min($page, $pages));
        return ['rows' => array_slice(array_values($rows), ($page - 1) * $size, $size), 'total' => $total, 'page' => $page, 'pages' => $pages, 'size' => $size];
    }
}
