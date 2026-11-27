<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\Storage\Database;
use OctavaWMS\WooCommerceInventory\Warehouse\OrderWorkbench;

final class OrdersWorkbenchScreen
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function labels(): array
    {
        return ['active' => __('Open warehouse tasks', 'nalichno-inventory'), 'review' => __('Needs review', 'nalichno-inventory'), 'reserved' => __('To pick', 'nalichno-inventory'), 'picked' => __('Ready to dispatch', 'nalichno-inventory'), 'awaiting' => __('Awaiting confirmation', 'nalichno-inventory'), 'dispatched' => __('Dispatched', 'nalichno-inventory'), 'released' => __('Released / history', 'nalichno-inventory'), 'external' => __('External warehouse transfers', 'nalichno-inventory'), 'unmanaged' => __('Native WooCommerce orders', 'nalichno-inventory'), 'all' => __('All warehouse states', 'nalichno-inventory')];
    }

    public static function reason(string $code): string
    {
        return match ($code) {
            'external_transfer_needs_review' => __('External transfer quantities need review.', 'nalichno-inventory'),
            'reservation_missing' => __('A confirmed warehouse reservation has not been recorded.', 'nalichno-inventory'),
            'order_changed' => __('Order items changed after the warehouse confirmation.', 'nalichno-inventory'),
            'reservation_mismatch' => __('Reserved quantities do not match the current order.', 'nalichno-inventory'),
            'picks_need_review' => __('Picking quantities or bin availability need review.', 'nalichno-inventory'),
            'stock_mismatch' => __('Warehouse quantities or bin allocations are inconsistent.', 'nalichno-inventory'),
            'order_status_mismatch' => __('The order status and warehouse reservation need reconciliation.', 'nalichno-inventory'),
            'fractional_order_quantity' => __('Fractional order quantities need review.', 'nalichno-inventory'),
            default => WorkflowScreen::message($code),
        };
    }

    public function render(): void
    {
        if (!current_user_can(Permissions::VIEW) || !current_user_can('edit_shop_orders')) {
            echo '<p>' . esc_html__('You do not have permission to view warehouse orders.', 'nalichno-inventory') . '</p>';
            return;
        }
        $query = WorkbenchUi::value('work_query');
        $filter = WorkbenchUi::value('work_state');
        $filter = in_array($filter, OrderWorkbench::FILTERS, true) ? $filter : 'active';
        $pageNumber = WorkbenchUi::page('work_page');
        $context = ['work_query' => $query, 'work_state' => $filter, 'work_page' => $pageNumber];
        $id = WorkbenchUi::id('order_id');
        echo '<div class="nalichno-workbench">';
        WorkbenchUi::status($this->db);
        if ($id) {
            echo '<p><a href="' . esc_url(WorkbenchUi::url('orders', $context)) . '">← ' . esc_html__('Back to warehouse work', 'nalichno-inventory') . '</a></p>';
            $order = wc_get_order($id);
            if ($order instanceof \WC_Order && current_user_can('edit_shop_order', $id)) {
                echo '<h3><a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html__('Order', 'nalichno-inventory') . ' #' . esc_html($order->get_order_number()) . '</a></h3>';
                (new WooScreens($this->db))->orderBox($order);
            } else {
                echo '<p>' . esc_html__('Order not found.', 'nalichno-inventory') . '</p>';
            }
            echo '</div>';
            return;
        }
        $page = (new OrderWorkbench($this->db))->page($query, $filter, $pageNumber);
        $context['work_page'] = $page['page'];
        echo '<header class="nalichno-work-heading"><div><h3>' . esc_html__('Daily warehouse work', 'nalichno-inventory') . '</h3><p>' . esc_html__('Find the next order to pick, review or dispatch. Warehouse progress is separate from WooCommerce status.', 'nalichno-inventory') . '</p></div><details class="nalichno-work-lookup"><summary>' . esc_html__('Open an order by ID', 'nalichno-inventory') . '</summary><form method="get"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="orders">';
        foreach ($context as $key => $value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
        }
        echo '<label>' . esc_html__('Order ID', 'nalichno-inventory') . ' <input type="number" name="order_id" min="1" required></label> ';
        submit_button(__('Open picking list', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</form></details></header>';
        WorkbenchUi::stats([__('Needs review', 'nalichno-inventory') => $page['counts']['review'], __('To pick', 'nalichno-inventory') => $page['counts']['reserved'], __('Ready to dispatch', 'nalichno-inventory') => $page['counts']['picked']]);
        WorkbenchUi::filters('orders', 'work_query', $query, 'work_state', $filter, self::labels(), $page['counts']);
        echo '<section class="nalichno-work-panel"><div class="nalichno-work-scroll"><table class="widefat nalichno-work-table"><thead><tr>';
        foreach ([__('Order', 'nalichno-inventory'), __('Warehouse / WooCommerce', 'nalichno-inventory'), __('Items and quantities', 'nalichno-inventory'), __('Confirmed bins', 'nalichno-inventory'), __('Next step', 'nalichno-inventory')] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($page['rows'] as $row) {
            $url = WorkbenchUi::url('orders', ['order_id' => $row['id']] + $context);
            echo '<tr><td><a class="nalichno-work-order" href="' . esc_url($url) . '">#' . esc_html($row['number']) . '</a><small>' . esc_html(wp_date(get_option('date_format'), $row['created'])) . '</small>' . ($row['mixed'] ? '<small>' . esc_html__('Mixed local / native stock', 'nalichno-inventory') . '</small>' : '') . '</td><td><span class="nalichno-work-badge nalichno-work-' . esc_attr($row['state']) . '">' . esc_html(self::labels()[$row['state']]) . '</span><small>' . esc_html(wc_get_order_status_name($row['woo_status'])) . '</small>';
            foreach ($row['issues'] as $issue) {
                echo '<p class="nalichno-work-reason">' . esc_html(self::reason($issue)) . '</p>';
            }
            echo '</td><td>';
            foreach ($row['lines'] as $line) {
                // translators: 1: required units; 2: reserved units.
                echo '<div class="nalichno-work-line"><strong>' . esc_html($line['label']) . '</strong><small>' . esc_html(sprintf(__('Required: %1$s · Reserved: %2$s', 'nalichno-inventory'), $line['required'], $line['managed'] ? $line['reserved'] : '—')) . '</small>';
                if (isset($line['external_warehouse'])) {
                    echo '<small>' . esc_html__('External warehouse', 'nalichno-inventory') . ': ' . esc_html($line['external_warehouse']) . '</small>';
                } elseif (!$line['managed']) {
                    echo '<small>' . esc_html__('Native WooCommerce stock', 'nalichno-inventory') . '</small>';
                } elseif ($line['shortage'] > 0) {
                    // translators: %s: units missing from the reservation.
                    echo '<small class="nalichno-work-reason">' . esc_html(sprintf(__('Shortage: %s', 'nalichno-inventory'), $line['shortage'])) . '</small>';
                }
                echo '</div>';
            }
            echo '</td><td>';
            $bins = false;
            foreach ($row['lines'] as $line) {
                if ($line['bins'] === []) {
                    continue;
                }
                $bins = true;
                echo '<div class="nalichno-work-line"><small>' . esc_html($line['sku'] ?: $line['label']) . '</small>';
                foreach ($line['bins'] as $bin) {
                    echo '<p>' . esc_html($bin['path']) . ' <strong>× ' . (int) $bin['quantity'] . '</strong>' . (!$bin['active'] ? ' · ' . esc_html__('Unavailable bin', 'nalichno-inventory') : '') . '</p>';
                }
                echo '</div>';
            }
            if (!$bins) {
                echo '<span class="description">' . esc_html__('No confirmed bins', 'nalichno-inventory') . '</span>';
            }
            $action = $row['state'] === 'review' ? __('Review order', 'nalichno-inventory') : __('Open warehouse work', 'nalichno-inventory');
            $print = wp_nonce_url(add_query_arg(['action' => 'nalichno_picking', 'order_id' => $row['id']], admin_url('admin-post.php')), 'nalichno_picking_' . $row['id']);
            echo '</td><td><a class="button" href="' . esc_url($url) . '">' . esc_html($action) . '</a><a class="nalichno-work-print" target="_blank" rel="noopener" href="' . esc_url($print) . '">' . esc_html__('Print picking list', 'nalichno-inventory') . '</a></td></tr>';
        }
        if ($page['rows'] === []) {
            echo '<tr><td colspan="5" class="nalichno-work-empty"><strong>' . esc_html__('No orders match these filters.', 'nalichno-inventory') . '</strong><p>' . esc_html__('Try another warehouse state or clear the search. Completed orders with unfinished warehouse work are included.', 'nalichno-inventory') . '</p></td></tr>';
        }
        echo '</tbody></table></div>';
        WorkbenchUi::pagination($page, 'orders', ['work_query' => $query, 'work_state' => $filter], 'work_page');
        echo '</section><p class="description">' . esc_html__('Viewing this workspace does not reserve, pick or dispatch stock. Confirm each operation inside its order.', 'nalichno-inventory') . '</p></div>';
    }
}
