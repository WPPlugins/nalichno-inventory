<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Schema, Stock, StorageException};
use OctavaWMS\WooCommerceInventory\Warehouse\{Availability, PickingList};
use OctavaWMS\WooCommerceInventory\Workflow\{Enrollment, Orders, Projection};
use Throwable;

final class WorkflowScreen
{
    public function __construct(private readonly Database $db)
    {
    }

    public function register(): void
    {
        add_action('admin_post_nalichno_workflow', [$this, 'action']);
        add_action('add_meta_boxes', [$this, 'boxes']);
        add_action('woocommerce_product_after_variable_attributes', [$this, 'variation'], 20, 3);
    }

    private function allowed(): bool
    {
        return current_user_can(Permissions::MANAGE) && (int) get_option(Schema::OPTION) === Schema::VERSION;
    }

    public static function url(string $tab, string $field, int $id): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => $tab, $field => $id], admin_url('admin.php'));
    }

    public function boxes(): void
    {
        if (!$this->allowed()) {
            return;
        }
        add_meta_box('nalichno_enrollment', __('Warehouse stock management', 'nalichno-inventory'), [$this, 'productBox'], 'product', 'side');
        foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_meta_box('nalichno_workflow', __('Warehouse workflow', 'nalichno-inventory'), [$this, 'orderBox'], $screen, 'side');
        }
    }

    public function productBox(object $post): void
    {
        $this->productLink((int) $post->ID);
    }

    private function productLink(int $id): void
    {
        if ($this->allowed()) {
            echo '<p><a href="' . esc_url(self::url('settings', 'enroll_product_id', $id)) . '">' . esc_html__('Review stock enrollment', 'nalichno-inventory') . '</a></p>';
        }
    }

    public function variation(int $loop, array $data, object $variation): void
    {
        $this->productLink((int) $variation->ID);
    }

    public function orderBox(object $object): void
    {
        $order = $object instanceof \WC_Order ? $object : wc_get_order((int) ($object->ID ?? 0));
        if ($this->allowed() && $order && current_user_can('edit_shop_order', $order->get_id())) {
            echo '<p><a href="' . esc_url(self::url('orders', 'order_id', $order->get_id())) . '">' . esc_html__('Manage reservation and dispatch', 'nalichno-inventory') . '</a></p>';
        }
    }

    public function settings(): void
    {
        if (!$this->allowed()) {
            return;
        }
        echo '<h3>' . esc_html__('Warehouse stock management', 'nalichno-inventory') . '</h3><p>' . esc_html__('Only enrolled products use local availability and reservations. Enrollment is never automatic.', 'nalichno-inventory') . '</p>';
        echo '<form method="get"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="settings"><label>' . esc_html__('Product or variation ID', 'nalichno-inventory') . ' <input name="enroll_product_id" type="number" min="1" required></label> ';
        submit_button(__('Review stock enrollment', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</form>';
        $id = WorkbenchUi::id('enroll_product_id');
        if (!$id || !current_user_can('edit_post', $id)) {
            return;
        }
        try {
            $service = new Enrollment($this->db, new Commands($this->db));
            $p = $service->preflight($id);
            echo '<h4>' . esc_html(Catalogue::label(Catalogue::product($id))) . '</h4>';
            if ($p['stock']) {
                echo '<p>' . esc_html__('Physical units', 'nalichno-inventory') . ': ' . (int) $p['stock']['physical'] . ' · ' . esc_html__('Reserved', 'nalichno-inventory') . ': ' . (int) $p['stock']['reserved'] . ' · ' . esc_html__('Unavailable', 'nalichno-inventory') . ': ' . (int) $p['stock']['held'] . '</p>';
            }
            if ((new Projection($this->db))->enabled($id)) {
                $this->start('disable', $id, $p['stock']['version']);
                $this->confirm(__('Checkout is paused and open orders are reconciled. Return stock control to WooCommerce using the current available quantity.', 'nalichno-inventory'));
                submit_button(__('Disable warehouse stock management', 'nalichno-inventory'), 'secondary');
                echo '</form>';
            } elseif ($p['issues'] !== []) {
                echo '<p><strong>' . esc_html__('Enrollment is blocked until these checks are resolved.', 'nalichno-inventory') . '</strong></p><ul>';
                foreach ($p['issues'] as $issue) {
                    echo '<li>' . esc_html(self::message($issue)) . '</li>';
                }
                echo '</ul>';
            } else {
                echo '<p>' . esc_html__('Enrollment replaces the WooCommerce stock quantity with local available stock. It does not add the opening balance to the existing quantity.', 'nalichno-inventory') . '</p>';
                echo '<p>' . esc_html__('Current WooCommerce quantity', 'nalichno-inventory') . ': ' . esc_html((string) ($p['woo']['_stock'] ?? '')) . '</p>';
                $this->start('enable', $id, $p['stock']['version']);
                echo '<input type="hidden" name="fingerprint" value="' . esc_attr($p['fingerprint']) . '"><p><label>' . esc_html__('Cutover reference', 'nalichno-inventory') . ' <input name="reference" required maxlength="255"></label></p>';
                $this->confirm(__('Checkout is paused for this product. Orders, stock counts and competing stock writers have been reconciled.', 'nalichno-inventory'));
                submit_button(__('Enable warehouse stock management', 'nalichno-inventory'));
                echo '</form>';
            }
        } catch (Throwable $e) {
            echo '<p>' . esc_html__('Warehouse information is unavailable.', 'nalichno-inventory') . '</p>';
        }
    }

    public function order(\WC_Order $order): void
    {
        if (!$this->allowed() || !current_user_can('edit_shop_orders') || !current_user_can('edit_shop_order', $order->get_id())) {
            return;
        }
        $service = new Orders($this->db, new Commands($this->db));
        $state = $service->state($order->get_id());
        echo '<section class="postbox nalichno-warehouse-workflow"><h3>' . esc_html__('Warehouse workflow', 'nalichno-inventory') . '</h3><p>' . esc_html__('These actions control enrolled items only. Shipping labels do not confirm dispatch.', 'nalichno-inventory') . '</p>';
        if ($order->get_meta('_nalichno_workflow_error')) {
            echo '<p class="notice notice-error">' . esc_html__('Warehouse reservation needs review; dispatch is blocked.', 'nalichno-inventory') . ' ' . esc_html(self::message((string) $order->get_meta('_nalichno_workflow_error'))) . '</p>';
        }
        if ($state === null || $state['state'] !== 'dispatched') {
            $this->start('sync', $order->get_id(), $state['version'] ?? 0);
            submit_button(__('Reconcile order reservation', 'nalichno-inventory'), 'secondary', 'submit', false);
            echo '</form>';
        }
        if (!$state || $state['demand'] === []) {
            echo '<p>' . esc_html__('No confirmed warehouse reservation.', 'nalichno-inventory') . '</p></section>';
            return;
        }
        echo '<p>' . esc_html__('Status', 'nalichno-inventory') . ': <strong>' . esc_html(self::stateLabel($state['state'])) . '</strong></p>';
        if (in_array($state['state'], ['reserved', 'picked'], true)) {
            $existing = [];
            foreach ($service->picks($order->get_id()) as $pick) {
                $existing[$pick['order_item_id']][$pick['location_id']] = $pick['quantity'];
            }
            $this->start('pick', $order->get_id(), $state['version']);
            foreach ($state['demand'] as $item => $line) {
                echo '<fieldset><legend><strong>' . esc_html(Catalogue::label(Catalogue::product($line['product_id']))) . ' · ' . (int) $line['quantity'] . '</strong></legend>';
                $stock = (new Availability($this->db))->product($line['product_id']);
                foreach ($stock['positions'] ?? [] as $bin) {
                    if (!$bin['pickable'] || $bin['quantity'] < 1) {
                        continue;
                    }
                    echo '<p><label>' . esc_html($bin['room'] . ' / ' . $bin['code']) . ' (' . (int) $bin['quantity'] . ') <input type="number" min="0" step="1" max="' . (int) $bin['quantity'] . '" name="picks[' . (int) $item . '][' . (int) $bin['id'] . ']" value="' . (int) ($existing[$item][$bin['id']] ?? 0) . '"></label></p>';
                }
                echo '</fieldset>';
            }
            $this->confirm(__('I checked the picking bins and quantities.', 'nalichno-inventory'));
            submit_button(__('Confirm picking locations', 'nalichno-inventory'), 'secondary');
            echo '</form>';
            if ($state['state'] === 'picked') {
                $this->start('dispatch', $order->get_id(), $state['version']);
                $this->confirm(__('I confirm that the picked items have physically left the warehouse.', 'nalichno-inventory'));
                submit_button(__('Confirm dispatch', 'nalichno-inventory'));
                echo '</form>';
            }
        } elseif ($state['state'] === 'dispatched') {
            echo '<p>' . esc_html__('Dispatch is recorded. Refunds do not make these units available without an inspected return.', 'nalichno-inventory') . '</p>';
            foreach ($state['dispatch']['demand'] as $item => $line) {
                $returned = (int) $this->db->scalar('SELECT quantity FROM `' . $this->db->table('return_lines') . '` WHERE order_id=%d AND order_item_id=%d', [$order->get_id(), $item]);
                $remaining = $line['quantity'] - $returned;
                if ($remaining < 1) {
                    continue;
                }
                $this->start('return', $order->get_id(), $state['version']);
                echo '<h4>' . esc_html(Catalogue::label(Catalogue::product($line['product_id']))) . '</h4><input type="hidden" name="item_id" value="' . (int) $item . '"><p><label>' . esc_html__('Inspected quantity', 'nalichno-inventory') . ' <input name="quantity" type="number" min="1" step="1" max="' . esc_attr((string) $remaining) . '" required></label></p><p><label>' . esc_html__('Unique inspection reference', 'nalichno-inventory') . ' <input name="reference" maxlength="191" required></label></p><p><label>' . esc_html__('Return outcome', 'nalichno-inventory') . ' <select name="outcome"><option value="quarantine">' . esc_html__('Quarantine: unavailable', 'nalichno-inventory') . '</option><option value="usable">' . esc_html__('Inspected and usable', 'nalichno-inventory') . '</option></select></label></p><p><label>' . esc_html__('Receiving bin for usable units', 'nalichno-inventory') . ' <select name="location_id"><option value="0">—</option>';
                $this->bins();
                echo '</select></label></p>';
                $this->confirm(__('I physically inspected these returned units.', 'nalichno-inventory'));
                submit_button(__('Record inspected return', 'nalichno-inventory'), 'secondary');
                echo '</form>';
            }
        }
        echo '</section>';
    }


    /** Read-only order/print view: never suggest dispatched units for a second pick. */
    public function pickingSummary(\WC_Order $order): bool
    {
        if (!$this->allowed() || !current_user_can('edit_shop_order', $order->get_id())) {
            return false;
        }
        $service = new Orders($this->db, new Commands($this->db));
        $state = $service->state($order->get_id());
        if (!$state || $state['demand'] === [] || !in_array($state['state'], ['reserved', 'picked', 'dispatched'], true)) {
            return false;
        }
        $reserved = $state['state'] === 'reserved';
        $suggestions = $reserved ? (new PickingList(new Availability($this->db)))->forReservation($state['demand']) : [];
        $picks = match ($state['state']) {
            'reserved' => [],
            'dispatched' => $state['dispatch']['picks'],
            default => $service->picks($order->get_id()),
        };
        $heading = $reserved ? __('Suggested room / bin', 'nalichno-inventory') : __('Confirmed Room / bin', 'nalichno-inventory');
        echo '<p>' . esc_html__('Recorded warehouse workflow. Viewing or printing does not reserve, pick or dispatch stock.', 'nalichno-inventory') . '</p>';
        if ($reserved) {
            echo '<p>' . esc_html__('Awaiting picking confirmation', 'nalichno-inventory') . '</p>';
        }
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Product', 'nalichno-inventory') . '</th><th>' . esc_html__('Units', 'nalichno-inventory') . '</th><th>' . esc_html($heading) . '</th><th>' . esc_html__('Status', 'nalichno-inventory') . '</th></tr></thead><tbody>';
        foreach ($state['demand'] as $item => $line) {
            echo '<tr><td>' . esc_html(Catalogue::label(Catalogue::product($line['product_id']))) . '</td><td>' . (int) $line['quantity'] . '</td><td>';
            if ($reserved) {
                $plan = $suggestions[$item];
                foreach ($plan['suggestions'] as $bin) {
                    echo '<p>' . esc_html($bin['room'] . ' / ' . $bin['bin']) . ': <strong>' . (int) $bin['quantity'] . '</strong></p>';
                }
                if ($plan['shortage'] > 0) {
                    echo '<p>' . esc_html__('Shortage', 'nalichno-inventory') . ': <strong>' . (int) $plan['shortage'] . '</strong></p>';
                }
            }
            foreach ($picks as $pick) {
                if ((int) $pick['order_item_id'] !== (int) $item) {
                    continue;
                }
                $l = $this->db->table('locations');
                $bin = $this->db->rows("SELECT l.code,r.code AS room FROM `$l` l LEFT JOIN `$l` r ON r.id=l.parent_id WHERE l.id=%d", [(int) $pick['location_id']])[0] ?? null;
                echo '<p>' . esc_html($bin ? $bin['room'] . ' / ' . $bin['code'] : '#' . $pick['location_id']) . ': <strong>' . (int) $pick['quantity'] . '</strong></p>';
            }
            echo '</td><td>' . esc_html(self::stateLabel($state['state'])) . '</td></tr>';
        }
        echo '</tbody></table>';
        return true;
    }

    private static function stateLabel(string $state): string
    {
        return match ($state) {
            'reserved' => __('Reserved', 'nalichno-inventory'),
            'picked' => __('Picking confirmed', 'nalichno-inventory'),
            'dispatched' => __('Dispatched', 'nalichno-inventory'),
            default => __('Reservation released', 'nalichno-inventory'),
        };
    }

    private function bins(): void
    {
        $l = $this->db->table('locations');
        foreach ($this->db->rows("SELECT l.id,l.code,r.code AS room FROM `$l` l JOIN `$l` r ON r.id=l.parent_id WHERE l.kind='bin' AND l.active=1 AND r.active=1 ORDER BY r.code,l.code") as $bin) {
            echo '<option value="' . (int) $bin['id'] . '">' . esc_html($bin['room'] . ' / ' . $bin['code']) . '</option>';
        }
    }

    private function start(string $operation, int $id, int $version): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="nalichno_workflow"><input type="hidden" name="operation" value="' . esc_attr($operation) . '"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '"><input type="hidden" name="version" value="' . esc_attr((string) $version) . '"><input type="hidden" name="key" value="' . esc_attr(wp_generate_uuid4()) . '">';
        wp_nonce_field('nalichno_workflow_' . $operation . '_' . $id);
    }

    private function confirm(string $label): void
    {
        echo '<p><label><input type="checkbox" name="confirmed" value="yes" required> ' . esc_html($label) . '</label></p>';
    }

    /** Testable command boundary; redirects are handled by action(). */
    public function handle(): array
    {
        if (!Request::isPost() || !$this->allowed()) {
            wp_die(esc_html__('You do not have permission to change inventory.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        $op = Request::post('operation');
        $id = absint(Request::post('id'));
        if (!in_array($op, ['enable', 'disable', 'sync', 'pick', 'dispatch', 'return'], true) || $id < 1) {
            throw new StorageException('invalid_workflow_action');
        }
        check_admin_referer('nalichno_workflow_' . $op . '_' . $id);
        (new Schema($this->db))->verify();
        $version = absint(Request::post('version'));
        $confirmed = Request::post('confirmed') === 'yes';
        $actor = (int) get_current_user_id();
        if (in_array($op, ['enable', 'disable'], true)) {
            if (!current_user_can('edit_post', $id)) {
                throw new StorageException('workflow_permission');
            }
            $enrollment = new Enrollment($this->db, new Commands($this->db));
            return $op === 'enable' ? $enrollment->enable($id, $version, Request::post('fingerprint'), $confirmed, Request::post('reference'), Request::post('key'), $actor) : $enrollment->disable($id, $version, $confirmed, Request::post('key'), $actor);
        }
        if (!current_user_can('edit_shop_orders') || !current_user_can('edit_shop_order', $id) || !($order = wc_get_order($id))) {
            throw new StorageException('workflow_permission');
        }
        $service = new Orders($this->db, new Commands($this->db));
        if ($op === 'sync') {
            return $service->synchronize($order, $actor);
        }
        if (!$confirmed) {
            throw new StorageException('staff_confirmation_required');
        }
        if ($op === 'pick') {
            if (!isset($_POST['picks']) || !is_array($_POST['picks'])) {
                throw new StorageException('invalid_pick');
            }
            $picks = [];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each item, bin and quantity is validated before adding it to the picks.
            foreach (wp_unslash($_POST['picks']) as $item => $bins) {
                if (!ctype_digit((string) $item) || !is_array($bins)) {
                    throw new StorageException('invalid_pick');
                }
                foreach ($bins as $location => $qty) {
                    if (!ctype_digit((string) $location) || !is_scalar($qty)) {
                        throw new StorageException('invalid_pick');
                    }
                    $n = Stock::quantity((string) $qty, true);
                    if ($n > 0) {
                        $picks[(int) $item][(int) $location] = $n;
                    }
                }
            }
            return $service->confirmPicks($order, $version, $picks, Request::post('key'), $actor);
        }
        if ($op === 'dispatch') {
            return $service->dispatch($order, $version, true, Request::post('key'), $actor);
        }
        $usable = Request::post('outcome') === 'usable';
        return $service->inspectedReturn($id, $version, absint(Request::post('item_id')), Stock::quantity(Request::post('quantity')), $usable ? absint(Request::post('location_id')) : 0, $usable, true, Request::post('reference'), $actor);
    }

    public function action(): void
    {
        try {
            $this->handle();
            $message = 'saved';
        } catch (StorageException $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            $message = 'workflow_unavailable';
        }
        $product = in_array(Request::post('operation'), ['enable', 'disable'], true);
        $url = self::url($product ? 'settings' : 'orders', $product ? 'enroll_product_id' : 'order_id', absint(Request::post('id')));
        wp_safe_redirect(add_query_arg('workflow_notice', $message, $url));
        exit;
    }

    public static function notice(): void
    {
        if (current_user_can(Permissions::MANAGE) && ($notice = WorkbenchUi::value('workflow_notice')) !== '') {
            echo '<p class="notice notice-info">' . esc_html(self::message(sanitize_key($notice))) . '</p>';
        }
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'saved' => __('Warehouse operation saved.', 'nalichno-inventory'),
            'competing_stock_writer' => __('Another stock writer is active. Resolve the conflict before enrollment.', 'nalichno-inventory'),
            'order_reconciliation_required' => __('Open orders or checkout holds need reconciliation.', 'nalichno-inventory'),
            'import_review_required' => __('Pending import rows still refer to this product.', 'nalichno-inventory'),
            'product_not_published' => __('Choose a published product or exact variation. Drafts are not enrolled.', 'nalichno-inventory'),
            'product_identity_or_condition_pending' => __('Product identity or condition is still unconfirmed.', 'nalichno-inventory'),
            'checkout_holds_required' => __('Enable temporary WooCommerce checkout holds before enrolling products.', 'nalichno-inventory'),
            'woocommerce_stock_disabled' => __('Enable WooCommerce stock management before enrolling products.', 'nalichno-inventory'),
            'checkout_storage_not_transactional' => __('WooCommerce stock tables must use transactional storage before enrollment.', 'nalichno-inventory'),
            'shared_parent_stock' => __('This variation shares parent stock. Reconcile it before separate enrollment.', 'nalichno-inventory'),
            'reservation_shortage', 'pick_shortage' => __('There is not enough available stock. Dispatch is blocked.', 'nalichno-inventory'),
            'stale_stock', 'stale_workflow', 'command_conflict' => __('This information changed. Reload and review before retrying.', 'nalichno-inventory'),
            'return_exceeds_dispatch' => __('The return exceeds the units dispatched for this line.', 'nalichno-inventory'),
            'incomplete_pick', 'pick_confirmation_required', 'invalid_pick' => __('Confirm exact picking quantities and locations before dispatch.', 'nalichno-inventory'),
            default => __('The operation is not confirmed. Review counts, permissions and current workflow state.', 'nalichno-inventory'),
        };
    }
}
