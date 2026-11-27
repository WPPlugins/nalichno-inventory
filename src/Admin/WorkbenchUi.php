<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Storage\Database;

/** Shared presentation helpers. All controls here use GET; stock actions remain separate. */
final class WorkbenchUi
{
    public static function url(string $tab, array $args = []): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => $tab] + $args, admin_url('admin.php'));
    }

    public static function value(string $key, int $length = 160): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET only selects or filters a view. Action handlers verify their own nonce.
        if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
            return '';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view input.
        $value = sanitize_text_field(wp_unslash($_GET[$key]));
        return function_exists('mb_substr') ? mb_substr($value, 0, $length, 'UTF-8') : substr($value, 0, $length);
    }

    public static function id(string $key, int $default = 0): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select a view target. Sensitive routes verify their own nonce and permissions.
        return isset($_GET[$key]) && is_scalar($_GET[$key]) ? absint(wp_unslash($_GET[$key])) : $default;
    }

    public static function page(string $key): int
    {
        return max(1, min(100000, self::id($key)));
    }

    public static function stats(array $values): void
    {
        echo '<div class="nalichno-work-stats">';
        foreach ($values as $label => $value) {
            echo '<div class="nalichno-work-stat"><span>' . esc_html($label) . '</span><strong>' . esc_html(number_format_i18n($value)) . '</strong></div>';
        }
        echo '</div>';
    }

    public static function filters(string $tab, string $queryKey, string $query, string $filterKey, string $filter, array $labels, array $counts): void
    {
        $searchLabel = $tab === 'orders' ? __('Find an order, product or SKU', 'nalichno-inventory') : __('Find a product, variation or SKU', 'nalichno-inventory');
        echo '<form method="get" class="nalichno-work-filters"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="' . esc_attr($tab) . '"><div><label for="nalichno-work-query">' . esc_html($searchLabel) . '</label><input id="nalichno-work-query" name="' . esc_attr($queryKey) . '" type="search" maxlength="160" value="' . esc_attr($query) . '"></div><div><label for="nalichno-work-filter">' . esc_html__('Show', 'nalichno-inventory') . '</label><select id="nalichno-work-filter" name="' . esc_attr($filterKey) . '">';
        foreach ($labels as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected($key, $filter, false) . '>' . esc_html($label . ' (' . ($counts[$key] ?? 0) . ')') . '</option>';
        }
        echo '</select></div><div class="nalichno-work-filter-actions">';
        submit_button(__('Apply filters', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '<a href="' . esc_url(self::url($tab)) . '">' . esc_html__('Clear filters', 'nalichno-inventory') . '</a></div></form>';
    }

    public static function pagination(array $page, string $tab, array $args, string $key): void
    {
        // translators: 1: result count; 2: current page; 3: total pages.
        echo '<nav class="nalichno-work-pagination" aria-label="' . esc_attr__('Results pages', 'nalichno-inventory') . '"><span>' . esc_html(sprintf(__('Results: %1$d · Page %2$d of %3$d', 'nalichno-inventory'), $page['total'], $page['page'], $page['pages'])) . '</span><div>';
        if ($page['page'] > 1) {
            echo '<a class="button" href="' . esc_url(self::url($tab, [$key => $page['page'] - 1] + $args)) . '">' . esc_html__('Previous page', 'nalichno-inventory') . '</a>';
        }
        if ($page['page'] < $page['pages']) {
            echo '<a class="button" href="' . esc_url(self::url($tab, [$key => $page['page'] + 1] + $args)) . '">' . esc_html__('Next page', 'nalichno-inventory') . '</a>';
        }
        echo '</div></nav>';
    }

    public static function status(Database $db): void
    {
        $count = (int) $db->scalar('SELECT COUNT(*) FROM `' . $db->table('enrollments') . '` WHERE enabled=1');
        $active = get_option('woocommerce_manage_stock') === 'yes';
        echo '<div class="nalichno-work-status' . (!$active ? ' nalichno-work-status-warning' : '') . '"><strong>' . esc_html__('Local warehouse', 'nalichno-inventory') . '</strong><span>';
        if ($count === 0) {
            echo esc_html__('No products enrolled. Online stock is still managed by WooCommerce.', 'nalichno-inventory');
        } elseif (!$active) {
            // translators: %d: number of enrolled products.
            echo esc_html(sprintf(__('Enrolled products: %d. WooCommerce stock management is disabled; enrolled products cannot be purchased.', 'nalichno-inventory'), $count));
        } else {
            // translators: %d: number of enrolled products.
            echo esc_html(sprintf(__('Enrolled products with active online stock and reservations: %d.', 'nalichno-inventory'), $count));
        }
        echo '</span></div>';
    }
}
