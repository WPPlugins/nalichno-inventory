<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Catalogue;
use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\Storage\Commands;
use OctavaWMS\WooCommerceInventory\Storage\Database;
use OctavaWMS\WooCommerceInventory\Storage\Schema;
use OctavaWMS\WooCommerceInventory\Storage\Stock;
use OctavaWMS\WooCommerceInventory\Storage\StorageException;
use Throwable;

final class InventoryScreen
{
    private readonly Stock $stock;

    public function __construct(private readonly Database $db)
    {
        $this->stock = new Stock($db, new Commands($db));
    }

    public function render(): void
    {
        if (current_user_can(Permissions::MANAGE)) echo '<p><a class="button" href="'.esc_url(PurchaseScreen::url(['new'=>'direct'])).'">'.esc_html__('Receive delivery','nalichno-inventory').'</a></p>';
        if (!current_user_can(Permissions::VIEW)) {
            echo '<p>' . esc_html__('You do not have permission to view inventory.', 'nalichno-inventory') . '</p>';
            return;
        }
        echo '<div class="nalichno-workbench">';
        WorkbenchUi::status($this->db);
        if (($notice = WorkbenchUi::value('stock_notice')) !== '') {
            echo '<div class="notice notice-info"><p>' . esc_html(self::message(sanitize_key($notice))) . '</p></div>';
        }
        $query = WorkbenchUi::value('product_query');
        $filter = WorkbenchUi::value('stock_filter');
        $filter = in_array($filter, \OctavaWMS\WooCommerceInventory\Warehouse\InventoryWorkbench::FILTERS, true) ? $filter : 'all';
        $id = self::integer(WorkbenchUi::value('product_id'));
        if ($id > 0) {
            echo '<p><a href="' . esc_url(WorkbenchUi::url('inventory', ['product_query' => $query, 'stock_filter' => $filter, 'stock_page' => WorkbenchUi::page('stock_page')])) . '">← ' . esc_html__('Back to inventory', 'nalichno-inventory') . '</a></p>';
            $this->product($id);
        } else {
            $this->overview($query, $filter);
        }
        echo '</div>';
    }

    private function overview(string $query, string $filter): void
    {
        $page = (new \OctavaWMS\WooCommerceInventory\Warehouse\InventoryWorkbench($this->db))->page($query, $filter, WorkbenchUi::page('stock_page'));
        $labels = ['all' => __('All local products', 'nalichno-inventory'), 'enrolled' => __('Enrolled products', 'nalichno-inventory'), 'native' => __('Native WooCommerce stock', 'nalichno-inventory'), 'review' => __('Needs review', 'nalichno-inventory'), 'unallocated' => __('Needs putaway', 'nalichno-inventory')];
        echo '<header class="nalichno-work-heading"><div><h3>' . esc_html__('Warehouse products', 'nalichno-inventory') . '</h3><p>' . esc_html__('See local stock and where online availability is managed.', 'nalichno-inventory') . '</p></div></header>';
        WorkbenchUi::stats([__('Physical units', 'nalichno-inventory') => $page['totals']['physical'], __('Reserved', 'nalichno-inventory') => $page['totals']['reserved'], __('Unavailable', 'nalichno-inventory') => $page['totals']['held'], __('Local sellable', 'nalichno-inventory') => $page['totals']['sellable']]);
        WorkbenchUi::filters('inventory', 'product_query', $query, 'stock_filter', $filter, $labels, $page['counts']);
        echo '<section class="nalichno-work-panel"><div class="nalichno-work-scroll"><table class="widefat nalichno-work-table"><thead><tr>';
        foreach ([__('Product', 'nalichno-inventory'), __('Physical units', 'nalichno-inventory'), __('Reserved', 'nalichno-inventory'), __('Unavailable', 'nalichno-inventory'), __('Local sellable', 'nalichno-inventory'), __('Unallocated', 'nalichno-inventory'), __('Online stock source', 'nalichno-inventory')] as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($page['rows'] as $row) {
            $url = WorkbenchUi::url('inventory', ['product_id' => $row['product_id'], 'product_query' => $query, 'stock_filter' => $filter, 'stock_page' => $page['page']]);
            echo '<tr><td><a href="' . esc_url($url) . '"><strong>' . esc_html($row['label']) . '</strong></a><details class="nalichno-work-bin-details"><summary>' . esc_html__('Bin allocation', 'nalichno-inventory') . '</summary><ul>';
            foreach ($row['positions'] as $bin) {
                if ($bin['quantity'] === 0) {
                    continue;
                }
                $path = $bin['id'] === 0 ? __('Unallocated', 'nalichno-inventory') : ($bin['room'] ?? '?') . ' / ' . ($bin['code'] ?? '?');
                echo '<li>' . esc_html($path) . ': ' . (int) $bin['quantity'] . ($bin['id'] > 0 && !$bin['pickable'] ? ' · ' . esc_html__('Unavailable bin', 'nalichno-inventory') : '') . '</li>';
            }
            echo '</ul></details></td>';
            foreach (['physical', 'reserved', 'held', 'sellable', 'unallocated'] as $key) {
                echo '<td class="nalichno-work-number">' . esc_html(number_format_i18n($row[$key])) . '</td>';
            }
            echo '<td><span class="nalichno-work-badge ' . ($row['enrolled'] ? 'nalichno-work-picked' : 'nalichno-work-unmanaged') . '">' . esc_html($row['enrolled'] ? __('Nalichno enrolled', 'nalichno-inventory') : __('Native WooCommerce stock', 'nalichno-inventory')) . '</span>';
            if ($row['review']) {
                echo '<small class="nalichno-work-reason">' . esc_html__('Stock or condition needs review.', 'nalichno-inventory') . '</small>';
            }
            echo '</td></tr>';
        }
        if ($page['rows'] === []) {
            echo '<tr><td colspan="7" class="nalichno-work-empty"><strong>' . esc_html__('No local products match these filters.', 'nalichno-inventory') . '</strong><p>' . esc_html__('Clear the filters or search the catalogue below for a product without local stock.', 'nalichno-inventory') . '</p></td></tr>';
        }
        echo '</tbody></table></div>';
        WorkbenchUi::pagination($page, 'inventory', ['product_query' => $query, 'stock_filter' => $filter], 'stock_page');
        echo '</section><p class="description">' . esc_html__('Totals follow the current filters. Local sellable stock excludes reservations, unavailable units and inactive or unallocated bins. Only enrolled products publish these quantities online.', 'nalichno-inventory') . '</p>';
        if ($query !== '') {
            $unopened = array_filter(Catalogue::search($query), fn ($product) => $this->stock->balance($product->get_id()) === null);
            if ($unopened !== []) {
                echo '<section class="nalichno-work-panel nalichno-work-catalogue"><h3>' . esc_html__('Catalogue products without local stock', 'nalichno-inventory') . '</h3><p>' . esc_html__('Select the exact variation to review its first warehouse balance. Up to 30 catalogue matches are checked; narrow the search if needed.', 'nalichno-inventory') . '</p><ul>';
                foreach ($unopened as $product) {
                    echo '<li><a href="' . esc_url(WorkbenchUi::url('inventory', ['product_id' => $product->get_id(), 'product_query' => $query, 'stock_filter' => $filter])) . '">' . esc_html(Catalogue::label($product)) . '</a></li>';
                }
                echo '</ul></section>';
            }
        }
    }

    private function product(int $id): void
    {
        $item = wc_get_product($id);
        $eligible = true;
        try {
            Catalogue::product($id);
        } catch (StorageException $error) {
            $eligible = false;
        }
        echo '<h3>' . esc_html($item ? Catalogue::label($item) : 'ID: ' . $id) . '</h3>';
        if ($item) {
            echo '<p><a href="' . esc_url(get_edit_post_link($item->get_parent_id() ?: $id)) . '">' . esc_html__('Edit WooCommerce product', 'nalichno-inventory') . '</a></p>';
        }
        $balance = $this->stock->balance($id);
        if (!$eligible) {
            echo '<p>' . esc_html__('This product is unavailable for new warehouse operations. Existing stock and history are retained.', 'nalichno-inventory') . '</p>';
        }
        if ($balance === null) {
            if ($eligible && current_user_can(Permissions::MANAGE)) {
                echo '<h4>' . esc_html__('Record opening stock', 'nalichno-inventory') . '</h4><p>' . esc_html__('Enter the verified total physical units once, across all locations. This becomes unallocated stock; allocate it below afterward. It is not added to the existing WooCommerce quantity. Do not include uncertain or damaged stock.', 'nalichno-inventory') . '</p>';
                $this->formStart('open', $id, 0);
                $this->quantityField(true);
                $this->reasonField();
                echo '<p><label><input type="checkbox" name="confirmed" value="1" required> ' . esc_html__('I verified the exact product, variant and physical count.', 'nalichno-inventory') . '</label></p>';
                submit_button(__('Save opening stock', 'nalichno-inventory'), 'primary', 'nalichno_open', false);
                echo '</form>';
            }
            return;
        }
        echo '<p><strong>' . esc_html__('Physical units', 'nalichno-inventory') . ': ' . esc_html($balance['physical']) . '</strong></p>';
        $positions = $this->stock->positions($id);
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Location', 'nalichno-inventory') . '</th><th>' . esc_html__('Units', 'nalichno-inventory') . '</th></tr></thead><tbody>';
        foreach ($positions as $position) {
            echo '<tr><td>' . esc_html($this->locationLabel((int) $position['location_id'], $position['code'] === null ? null : ($position['room_code'] ?? '?') . ' / ' . $position['code'])) . '</td><td>' . esc_html($position['quantity']) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($eligible && current_user_can(Permissions::MANAGE)) {
            echo '<h4>' . esc_html__('Allocate or transfer stock', 'nalichno-inventory') . '</h4><p>' . esc_html__('Move existing units from Unallocated or a bin into another location. The physical total does not change.', 'nalichno-inventory') . '</p>';
            $this->formStart('transfer', $id, (int) $balance['version']);
            echo '<p><label>' . esc_html__('From location', 'nalichno-inventory') . ' <select name="from" required><option value="">—</option>';
            foreach ($positions as $position) {
                if ((int) $position['quantity'] > 0) {
                    echo '<option value="' . (int) $position['location_id'] . '">' . esc_html($this->locationLabel((int) $position['location_id'], $position['code'] === null ? null : ($position['room_code'] ?? '?') . ' / ' . $position['code']) . ' (' . $position['quantity'] . ')') . '</option>';
                }
            }
            echo '</select></label></p><p><label>' . esc_html__('To location', 'nalichno-inventory') . ' <select name="to" required><option value="">—</option><option value="0">' . esc_html__('Unallocated', 'nalichno-inventory') . '</option>';
            $locationTable = $this->db->table('locations');
            foreach ($this->db->rows("SELECT b.id,CONCAT(r.code,' / ',b.code) AS code FROM `$locationTable` b JOIN `$locationTable` r ON r.id=b.parent_id WHERE b.kind='bin' AND b.active=1 AND r.kind='room' AND r.active=1 ORDER BY r.code,b.code") as $location) {
                echo '<option value="' . (int) $location['id'] . '">' . esc_html($location['code']) . '</option>';
            }
            echo '</select></label></p>';
            $this->quantityField();
            $this->reasonField();
            submit_button(__('Move stock', 'nalichno-inventory'), 'primary', 'nalichno_transfer', false);
            echo '</form><h4>' . esc_html__('Receive additional stock', 'nalichno-inventory') . '</h4><p>' . esc_html__('Use only for a new receipt after the opening count. Received units are added to Unallocated.', 'nalichno-inventory') . '</p>';
            $this->formStart('receive', $id, (int) $balance['version']);
            $this->quantityField();
            $this->reasonField();
            submit_button(__('Receive stock', 'nalichno-inventory'), 'secondary', 'nalichno_receive', false);
            echo '</form>';
        }
        $this->history($id);
    }

    private function history(int $product): void
    {
        $page = max(1, self::integer(WorkbenchUi::value('history_page')));
        $rows = $this->stock->history($product, $page);
        echo '<h4>' . esc_html__('Movement history', 'nalichno-inventory') . '</h4><table class="widefat striped"><thead><tr>';
        foreach ([__('UTC time', 'nalichno-inventory'), __('Operation', 'nalichno-inventory'), __('Units', 'nalichno-inventory'), __('From location', 'nalichno-inventory'), __('To location', 'nalichno-inventory'), __('Reason / reference', 'nalichno-inventory'), __('Actor ID', 'nalichno-inventory')] as $heading) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $details = json_decode($row['details'], true, 512, JSON_THROW_ON_ERROR);
            $operation = match ($row['kind']) {
                'opening' => __('Opening stock', 'nalichno-inventory'),
                'receive' => __('Receipt', 'nalichno-inventory'),
                'transfer' => __('Transfer', 'nalichno-inventory'),
                default => $row['kind'],
            };
            echo '<tr>';
            foreach ([$row['created_at'], $operation, $details['quantity'] ?? '', $this->historyLocation($details['from'] ?? null), $this->historyLocation($details['to'] ?? null), $row['reason'], $row['actor_id']] as $cell) {
                echo '<td>' . esc_html((string) $cell) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
        $this->pagination($page, count($rows), 'history_page', $product);
    }

    private function historyLocation(?int $id): string
    {
        if ($id === null) {
            return '—';
        }
        $code = $id > 0 ? $this->db->scalar('SELECT code FROM `' . $this->db->table('locations') . '` WHERE id=%d', [$id]) : null;
        return $this->locationLabel($id, $code);
    }

    private function locationLabel(int $id, ?string $code): string
    {
        return $id === 0 ? __('Unallocated', 'nalichno-inventory') : ($code ?? '#' . $id);
    }

    private function pagination(int $page, int $count, string $parameter, int $product): void
    {
        echo '<p>';
        if ($page > 1) {
            echo '<a class="button" href="' . esc_url(add_query_arg($parameter, $page - 1, self::url($product))) . '">' . esc_html__('Previous', 'nalichno-inventory') . '</a> ';
        }
        if ($count === 30) {
            echo '<a class="button" href="' . esc_url(add_query_arg($parameter, $page + 1, self::url($product))) . '">' . esc_html__('Next', 'nalichno-inventory') . '</a>';
        }
        echo '</p>';
    }

    private function formStart(string $operation, int $product, int $version): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('nalichno_stock', '_wpnonce', false);
        foreach (['action' => 'nalichno_stock', 'operation' => $operation, 'product_id' => $product, 'version' => $version, 'key' => wp_generate_uuid4()] as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }
    }

    private function quantityField(bool $allowZero = false): void
    {
        echo '<p><label>' . esc_html__('Exact whole units', 'nalichno-inventory') . ' <input type="number" name="quantity" min="' . ($allowZero ? 0 : 1) . '" max="' . esc_attr((string) Stock::MAX_QUANTITY) . '" step="1" required></label></p>';
    }

    private function reasonField(): void
    {
        echo '<p><label>' . esc_html__('Reason / reference', 'nalichno-inventory') . ' <input name="reason" maxlength="255" required class="regular-text"></label></p>';
    }

    public function action(): void
    {
        if (!Request::isPost() || !current_user_can(Permissions::MANAGE)) {
            wp_die(esc_html__('You do not have permission to change inventory.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        check_admin_referer('nalichno_stock');
        $product = self::integer(Request::post('product_id'));
        $notice = 'saved';
        try {
            if ((int) get_option(Schema::OPTION, 0) !== Schema::VERSION) {
                throw new StorageException('schema_incomplete');
            }
            (new Schema($this->db))->verify();
            $operation = Request::post('operation');
            $quantity = Stock::quantity(Request::post('quantity'), $operation === 'open');
            $reason = Request::post('reason');
            $key = Request::post('key');
            $actor = (int) get_current_user_id();
            $version = self::integer(Request::post('version'));
            if ($operation === 'open' && Request::post('confirmed') === '1') {
                $this->stock->open($product, $quantity, $reason, $key, $actor);
            } elseif ($operation === 'receive') {
                $this->stock->receive($product, $quantity, $version, $reason, $key, $actor);
            } elseif ($operation === 'transfer' && Request::post('from') !== '' && Request::post('to') !== '') {
                $this->stock->transfer($product, self::integer(Request::post('from'), -1), self::integer(Request::post('to'), -1), $quantity, $version, $reason, $key, $actor);
            } else {
                throw new StorageException('invalid_transfer');
            }
        } catch (StorageException $error) {
            $notice = $error->getMessage();
        } catch (Throwable $error) {
            $notice = 'storage_error';
        }
        wp_safe_redirect(add_query_arg('stock_notice', $notice, self::url($product)));
        exit;
    }

    private static function integer(mixed $value, int $fallback = 0): int
    {
        return is_string($value) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $value) ? (int) $value : $fallback;
    }

    private static function url(int $product = 0): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => 'inventory', 'product_id' => max(0, $product)], admin_url('admin.php'));
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'saved' => __('Stock operation saved.', 'nalichno-inventory'),
            'invalid_product' => __('Select a valid physical product or an exact variation.', 'nalichno-inventory'),
            'invalid_quantity' => __('Enter an exact whole quantity within the displayed limits.', 'nalichno-inventory'),
            'invalid_reason' => __('Enter a reason or reference of up to 255 characters.', 'nalichno-inventory'),
            'opening_exists' => __('Opening stock already exists. Allocate those units or record a new receipt.', 'nalichno-inventory'),
            'stale_stock' => __('Stock changed since this form was loaded. Review current quantities before retrying.', 'nalichno-inventory'),
            'invalid_transfer' => __('Confirm opening stock, or choose two different locations for a transfer.', 'nalichno-inventory'),
            'inactive_location' => __('The destination is missing or archived. Select an active location.', 'nalichno-inventory'),
            'insufficient_position' => __('The source location has insufficient units.', 'nalichno-inventory'),
            'stock_workflow_required', 'stock_mismatch' => __('Stock needs reconciliation before this operation. No change was saved.', 'nalichno-inventory'),
            'command_conflict' => __('This request was already used with different details. Reload and review stock.', 'nalichno-inventory'),
            default => __('The operation could not be confirmed. Reload inventory to check the result before retrying.', 'nalichno-inventory'),
        };
    }
}
