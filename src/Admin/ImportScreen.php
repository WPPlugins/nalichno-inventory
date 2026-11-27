<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\Import\Imports;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Schema, Stock, StorageException};
use Throwable;

final class ImportScreen
{
    private readonly Imports $imports;

    public function __construct(private readonly Database $db)
    {
        $this->imports = new Imports($db, new Commands($db));
    }

    private static function url(int $id = 0, array $extra = []): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => 'import', 'import_id' => $id] + $extra + ['row_filter' => self::filter(), 'row_query' => WorkbenchUi::value('row_query', 200)], admin_url('admin.php'));
    }

    private static function integer(string $value): int
    {
        return preg_match('/^(0|[1-9][0-9]{0,17})$/D', $value) ? (int) $value : 0;
    }

    public function render(): void
    {
        echo '<div class="nalichno-import">';
        if (($notice = WorkbenchUi::value('import_notice')) !== '') {
            echo '<div class="notice notice-info"><p>' . esc_html(self::message($notice)) . '</p></div>';
        }
        $id = self::integer(WorkbenchUi::value('import_id', 200));
        echo '<div class="nalichno-import-tools"><details class="nalichno-panel"><summary>' . esc_html__('Workbook reviews', 'nalichno-inventory') . '</summary><ul>';
        foreach ($this->imports->listing() as $import) {
            echo '<li><a href="' . esc_url(self::url((int) $import['id'])) . '">#' . (int) $import['id'] . ' · ' . esc_html(substr($import['source_hash'], 0, 12)) . '</a> · ' . esc_html($import['status']) . ' · ' . esc_html($import['created_at']) . '</li>';
        }
        echo '</ul></details>';
        if (current_user_can(Permissions::MANAGE)) {
            echo '<details class="nalichno-panel"' . ($id < 1 ? ' open' : '') . '><summary>' . esc_html__('Upload Excel for review', 'nalichno-inventory') . '</summary>';
            $this->form('upload', [], true);
            echo '<p>' . esc_html__('XLSX, first worksheet, columns A–H: Bin, Model/SKU, Description, Color/size, Quantity, Packaging, Note, Source reference. Maximum 500 data rows and 2 MB.', 'nalichno-inventory') . '</p><p><label>' . esc_html__('Workbook file', 'nalichno-inventory') . ' <input type="file" name="workbook" accept=".xlsx" required></label></p>';
            submit_button(__('Preview workbook', 'nalichno-inventory'), 'secondary', 'submit', false);
            echo '</form></details>';
        }
        echo '</div>';
        if ($id < 1) {
            echo '</div>';
            return;
        }
        $import = $this->imports->get($id);
        $review = $import['review'];
        $counts = array_count_values(array_column($review['decisions'], 'state'));
        $mapped = count(array_filter($review['decisions'], static fn ($d) => $d['product_id'] > 0));
        echo '<header class="nalichno-workbook-header"><div><p class="nalichno-eyebrow">' . esc_html__('Workbook review', 'nalichno-inventory') . ' #' . esc_attr((string) $id) . '</p><h2>' . esc_html($review['source']['sheet']) . '</h2><p class="description">' . esc_html__('Match products, review each row, then check complete product totals.', 'nalichno-inventory') . '</p></div><span class="nalichno-pill">' . esc_html__('Review only — saving does not post stock', 'nalichno-inventory') . '</span></header>';
        echo '<div class="nalichno-summary" aria-label="' . esc_attr__('Review summary', 'nalichno-inventory') . '">';
        foreach ([__('Proposed matches', 'nalichno-inventory') => $mapped, __('Needs a match', 'nalichno-inventory') => count($review['decisions']) - $mapped, __('Pending review', 'nalichno-inventory') => $counts['pending'] ?? 0, __('Approved', 'nalichno-inventory') => $counts['approved'] ?? 0, __('Posted product groups', 'nalichno-inventory') => count($review['posted'])] as $label => $count) {
            echo '<div class="nalichno-stat"><strong>' . (int) $count . '</strong><span>' . esc_html($label) . '</span></div>';
        }
        echo '</div><details class="nalichno-source-fingerprint"><summary>' . esc_html__('Source fingerprint', 'nalichno-inventory') . '</summary><code>' . esc_html($import['source_hash']) . '</code></details>';
        $filtered = $this->filteredRows($review);
        if (current_user_can(Permissions::MANAGE)) {
            $this->editor($id, $review, $filtered);
        }
        $this->rowTable($id, $review, $filtered, $counts, $mapped);
        if (current_user_can(Permissions::MANAGE)) {
            $this->groups($id, $review);
        }
        echo '</div>';
    }

    private static function filter(): string
    {
        $filter = WorkbenchUi::value('row_filter', 200);
        return in_array($filter, ['unmapped', 'pending', 'approved', 'excluded'], true) ? $filter : 'all';
    }

    private function filteredRows(array $review): array
    {
        $filter = self::filter();
        $query = trim(WorkbenchUi::value('row_query', 200));
        return array_values(array_filter($review['source']['rows'], static function ($source) use ($review, $filter, $query): bool {
            $decision = $review['decisions'][$source['row']];
            if (($filter === 'unmapped' && $decision['product_id'] > 0) || (in_array($filter, ['pending', 'approved', 'excluded'], true) && $decision['state'] !== $filter)) {
                return false;
            }
            $text = $source['row'] . ' ' . implode(' ', $source['cells']);
            return $query === '' || (function_exists('mb_stripos') ? mb_stripos($text, $query) : stripos($text, $query)) !== false;
        }));
    }

    private function rowTable(int $id, array $review, array $rows, array $counts, int $mapped): void
    {
        echo '<section class="nalichno-panel nalichno-row-list" id="nalichno-rows"><div class="nalichno-panel-heading"><h3>' . esc_html__('Workbook rows', 'nalichno-inventory') . '</h3><span class="description">' . count($rows) . ' / ' . count($review['source']['rows']) . '</span></div><nav class="nalichno-filters" aria-label="' . esc_attr__('Filter workbook rows', 'nalichno-inventory') . '">';
        foreach (['all' => [__('All rows', 'nalichno-inventory'), count($review['source']['rows'])], 'unmapped' => [__('Needs a match', 'nalichno-inventory'), count($review['decisions']) - $mapped], 'pending' => [__('Pending review', 'nalichno-inventory'), $counts['pending'] ?? 0], 'approved' => [__('Approved', 'nalichno-inventory'), $counts['approved'] ?? 0], 'excluded' => [__('Excluded', 'nalichno-inventory'), $counts['excluded'] ?? 0]] as $filter => [$label, $count]) {
            echo '<a class="button' . (self::filter() === $filter ? ' button-primary' : '') . '"' . (self::filter() === $filter ? ' aria-current="page"' : '') . ' href="' . esc_url(self::url($id, ['row_filter' => $filter, 'row' => 0])) . '#nalichno-rows">' . esc_html($label) . ' <span>(' . (int) $count . ')</span></a>';
        }
        echo '</nav><form method="get" class="nalichno-row-search"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="import"><input type="hidden" name="import_id" value="' . esc_attr((string) $id) . '"><input type="hidden" name="row_filter" value="' . esc_attr(self::filter()) . '"><label for="nalichno-row-query">' . esc_html__('Find a workbook row', 'nalichno-inventory') . '</label><div><input type="search" id="nalichno-row-query" name="row_query" value="' . esc_attr(WorkbenchUi::value('row_query', 200)) . '" maxlength="200" placeholder="' . esc_attr__('Model, bin, note or row number', 'nalichno-inventory') . '"> ';
        submit_button(__('Filter rows', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</div></form><div class="nalichno-table-scroll"><table class="widefat striped"><thead><tr>';
        foreach ([__('Excel row', 'nalichno-inventory'), __('Workbook item and evidence', 'nalichno-inventory'), __('WooCommerce product', 'nalichno-inventory'), __('Reviewed quantity / bin', 'nalichno-inventory'), __('Status', 'nalichno-inventory')] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $selectedRow = self::integer(WorkbenchUi::value('row', 200));
        foreach ($rows as $source) {
            $decision = $review['decisions'][$source['row']];
            echo '<tr' . ($selectedRow === $source['row'] ? ' class="nalichno-current-row"' : '') . '><th scope="row"><a href="' . esc_url(self::url($id, ['row' => $source['row']])) . '#nalichno-review">#' . (int) $source['row'] . '</a></th><td><strong>' . esc_html($source['cells'][1]) . '</strong><p class="nalichno-table-meta">' . esc_html($source['cells'][3]) . '</p><p class="nalichno-table-meta">' . esc_html__('Source quantity / bin', 'nalichno-inventory') . ': ' . esc_html($source['cells'][4] . ' / ' . $source['cells'][0]) . '</p></td><td>';
            $this->productLabel((int) $decision['product_id']);
            echo '</td><td>' . esc_html($decision['quantity'] === '' ? '—' : $decision['quantity']) . '<br><span class="description">' . esc_html($this->binLabel((int) $decision['location_id'])) . '</span></td><td><span class="nalichno-status nalichno-status-' . esc_attr($decision['state']) . '">' . esc_html(self::decisionLabel($decision['state'])) . '</span>' . (isset($review['posted'][$decision['product_id']]) ? '<p>' . esc_html__('Posted', 'nalichno-inventory') . '</p>' : '') . '</td></tr>';
        }
        if ($rows === []) {
            echo '<tr><td colspan="5">' . esc_html__('No workbook rows match these filters.', 'nalichno-inventory') . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }

    private static function decisionLabel(string $state): string
    {
        return match ($state) {
            'approved' => __('Approved', 'nalichno-inventory'),
            'excluded' => __('Excluded', 'nalichno-inventory'),
            default => __('Pending review', 'nalichno-inventory'),
        };
    }

    private function productLabel(int $id): void
    {
        $product = $id > 0 ? wc_get_product($id) : false;
        echo $product ? '<a href="' . esc_url(WooScreens::allocationUrl($id)) . '">' . esc_html(Catalogue::label($product)) . '</a>' : esc_html__('Unmapped', 'nalichno-inventory');
    }

    private function binLabel(int $id): string
    {
        $table = $this->db->table('locations');
        return (string) ($this->db->scalar("SELECT CONCAT(r.code,' / ',b.code) FROM `$table` b JOIN `$table` r ON r.id=b.parent_id WHERE b.id=%d", [$id]) ?? '—');
    }

    private function editor(int $id, array $review, array $visibleRows): void
    {
        $number = self::integer(WorkbenchUi::value('row', 200));
        $source = null;
        foreach ($review['source']['rows'] as $row) {
            if ($row['row'] === $number) {
                $source = $row;
                break;
            }
        }
        if (!$source) {
            echo '<div class="nalichno-panel nalichno-empty"><p>' . esc_html__('Select an Excel row below to review its mapping.', 'nalichno-inventory') . '</p></div>';
            return;
        }
        $decision = $review['decisions'][$number];
        $numbers = array_column($visibleRows, 'row');
        if (!in_array($number, $numbers, true)) {
            $numbers = array_column($review['source']['rows'], 'row');
        }
        $position = array_search($number, $numbers, true);
        echo '<section id="nalichno-review" class="nalichno-review-workspace"><header class="nalichno-review-heading"><div><p class="nalichno-eyebrow">' . esc_html__('Row review', 'nalichno-inventory') . '</p><h2>' . esc_html__('Review Excel row', 'nalichno-inventory') . ' ' . esc_html((string) $number) . ' <span class="nalichno-status nalichno-status-' . esc_attr($decision['state']) . '">' . esc_html(self::decisionLabel($decision['state'])) . '</span></h2></div><nav aria-label="' . esc_attr__('Review navigation', 'nalichno-inventory') . '">';
        if ($position > 0) {
            echo '<a class="button" href="' . esc_url(self::url($id, ['row' => $numbers[$position - 1]])) . '#nalichno-review">' . esc_html__('Previous row', 'nalichno-inventory') . '</a> ';
        }
        if (isset($numbers[$position + 1])) {
            echo '<a class="button" href="' . esc_url(self::url($id, ['row' => $numbers[$position + 1]])) . '#nalichno-review">' . esc_html__('Next row', 'nalichno-inventory') . '</a> ';
        }
        echo '<a class="button" href="#nalichno-rows">' . esc_html__('All workbook rows', 'nalichno-inventory') . '</a></nav></header><div class="nalichno-review-grid"><aside class="nalichno-source-column"><section class="nalichno-panel"><div class="nalichno-panel-heading"><h3>' . esc_html__('From the workbook', 'nalichno-inventory') . '</h3><span class="nalichno-pill">' . esc_html__('Original values', 'nalichno-inventory') . '</span></div><h4 class="nalichno-source-model">' . esc_html($source['cells'][1]) . '</h4><dl class="nalichno-source-data">';
        foreach ([__('Source bin', 'nalichno-inventory') => $source['cells'][0], __('Color / size', 'nalichno-inventory') => $source['cells'][3], __('Recorded quantity', 'nalichno-inventory') => $source['cells'][4], __('Description', 'nalichno-inventory') => $source['cells'][2], __('Packaging', 'nalichno-inventory') => $source['cells'][5], __('Source reference', 'nalichno-inventory') => $source['cells'][7]] as $label => $value) {
            echo '<div><dt>' . esc_html($label) . '</dt><dd>' . nl2br(esc_html($value === '' ? '—' : $value)) . '</dd></div>';
        }
        echo '</dl>';
        if ($source['cells'][6] !== '') {
            echo '<div class="nalichno-original-note"><h4>' . esc_html__('Original notes', 'nalichno-inventory') . '</h4><p>' . nl2br(esc_html($source['cells'][6])) . '</p></div>';
        }
        echo '</section>';
        if (!empty($decision['proposal_note'])) {
            echo '<section class="nalichno-panel nalichno-proposal-note"><h3>' . esc_html__('Mapping evidence', 'nalichno-inventory') . '</h3><p>' . nl2br(esc_html($decision['proposal_note'])) . '</p></section>';
        }
        echo '</aside><div class="nalichno-decision-column">';
        if (isset($review['posted'][$decision['product_id']])) {
            echo '<div class="nalichno-panel"><p>' . esc_html__('This product group is posted. Its source decisions are preserved.', 'nalichno-inventory') . '</p></div></div></div></section>';
            return;
        }
        $chosen = self::integer(WorkbenchUi::value('choose_product', 200)) ?: (int) $decision['product_id'];
        $query = WorkbenchUi::value('product_query', 200) ?: $source['cells'][1];
        echo '<section class="nalichno-panel"><div class="nalichno-panel-heading"><h3>' . esc_html__('Match a WooCommerce product', 'nalichno-inventory') . '</h3></div><form method="get" action="' . esc_url(admin_url('admin.php')) . '#nalichno-review" class="nalichno-product-search"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="import"><input type="hidden" name="import_id" value="' . esc_attr((string) $id) . '"><input type="hidden" name="row" value="' . esc_html((string) $number) . '"><input type="hidden" name="row_filter" value="' . esc_attr(self::filter()) . '"><input type="hidden" name="row_query" value="' . esc_attr(WorkbenchUi::value('row_query', 200)) . '"><label for="nalichno-product-query">' . esc_html__('Find product or variation by name, SKU or ID', 'nalichno-inventory') . '</label><div><input id="nalichno-product-query" name="product_query" value="' . esc_attr($query) . '" maxlength="200"> ';
        submit_button(__('Search products', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</div></form>';
        $products = [];
        foreach (array_merge($decision['candidates'], $chosen > 0 ? [$chosen] : []) as $candidate) {
            $item = wc_get_product($candidate);
            if ($item) {
                $products[$item->get_id()] = $item;
            }
        }
        foreach (Catalogue::search($query) as $item) {
            $products[$item->get_id()] = $item;
        }
        echo '<ul class="nalichno-product-candidates">';
        foreach ($products as $productId => $product) {
            echo '<li class="nalichno-candidate' . ($chosen === $productId ? ' is-selected' : '') . '"><a href="' . esc_url(self::url($id, ['row' => $number, 'choose_product' => $productId, 'product_query' => $query])) . '#nalichno-review"><strong>' . esc_html($product->get_name()) . '</strong><span>' . esc_html('ID: ' . $productId . ' · SKU: ' . ($product->get_sku() ?: '—') . ($product->is_type('variation') ? ' · ' . wp_strip_all_tags(wc_get_formatted_variation($product, true, true, false)) : '')) . '</span></a>';
            if ($chosen === $productId) {
                echo '<span class="nalichno-pill">' . esc_html__('Selected', 'nalichno-inventory') . '</span>';
            }
            echo '</li>';
        }
        if ($products === []) {
            echo '<li class="description">' . esc_html__('No matching products. Try another name, SKU or product ID.', 'nalichno-inventory') . '</li>';
        }
        echo '</ul><p class="description">' . esc_html__('Selecting a candidate fills the review form. Save the row to keep the selection.', 'nalichno-inventory') . '</p></section>';
        $this->form('review', ['import_id' => $id, 'version' => $review['version'], 'row' => $number]);
        echo '<section class="nalichno-panel"><h3>' . esc_html__('Review the allocation', 'nalichno-inventory') . '</h3><div class="nalichno-chosen-product">';
        $this->productLabel($chosen);
        echo '</div><div class="nalichno-fields"><div class="nalichno-field nalichno-field-wide"><label for="nalichno-product-id">' . esc_html__('WooCommerce product / variation ID', 'nalichno-inventory') . '</label><input id="nalichno-product-id" type="number" name="product_id" min="0" step="1" value="' . esc_attr((string) $chosen) . '"></div><div class="nalichno-field"><label for="nalichno-quantity">' . esc_html__('Exact whole units', 'nalichno-inventory') . '</label><input id="nalichno-quantity" type="number" name="quantity" min="0" max="' . esc_attr((string) Stock::MAX_QUANTITY) . '" step="1" value="' . esc_attr($decision['quantity']) . '"></div><div class="nalichno-field"><label for="nalichno-location">' . esc_html__('Room / bin', 'nalichno-inventory') . '</label><select id="nalichno-location" name="location_id"><option value="0">—</option>';
        $table = $this->db->table('locations');
        foreach ($this->db->rows("SELECT b.id,CONCAT(r.code,' / ',b.code) AS path FROM `$table` b JOIN `$table` r ON r.id=b.parent_id WHERE b.kind='bin' AND b.active=1 AND r.kind='room' AND r.active=1 ORDER BY r.code,b.code") as $bin) {
            echo '<option value="' . (int) $bin['id'] . '"' . selected($bin['id'], $decision['location_id'], false) . '>' . esc_html($bin['path']) . '</option>';
        }
        echo '</select></div><div class="nalichno-field nalichno-field-wide"><label for="nalichno-state">' . esc_html__('Decision', 'nalichno-inventory') . '</label><select id="nalichno-state" name="state">';
        foreach (['pending', 'approved', 'excluded'] as $state) {
            echo '<option value="' . esc_attr($state) . '"' . selected($state, $decision['state'], false) . '>' . esc_html(self::decisionLabel($state)) . '</option>';
        }
        echo '</select></div><div class="nalichno-field nalichno-field-wide"><label for="nalichno-evidence">' . esc_html__('Review evidence / recount reference', 'nalichno-inventory') . '</label><textarea id="nalichno-evidence" name="review_note" maxlength="500" rows="3">' . esc_textarea($decision['note']) . '</textarea></div></div><div class="nalichno-confirmation"><label><input type="checkbox" name="condition_ok" value="1"' . checked($decision['condition_ok'], true, false) . '> <span>' . esc_html__('I verified the exact item, variant, count, bin and usable condition. Damaged or discounted items were inspected before approval.', 'nalichno-inventory') . '</span></label></div><div class="nalichno-save-row">';
        submit_button(__('Save row review', 'nalichno-inventory'), 'primary', 'submit', false);
        echo '<span>' . esc_html__('Saving a review does not post quantities.', 'nalichno-inventory') . '</span></div></section></form></div></div></section>';
    }

    private function groups(int $id, array $review): void
    {
        $groups = [];
        foreach ($review['decisions'] as $number => $decision) {
            if ($decision['state'] === 'approved') {
                $groups[$decision['product_id']][] = $number;
            }
        }
        echo '<details class="nalichno-panel nalichno-posting-review"><summary>' . esc_html__('Review product totals before posting', 'nalichno-inventory') . ' <span>(' . count($groups) . ')</span></summary>';
        if ($groups === []) {
            echo '<p class="description">' . esc_html__('No approved product groups yet. Review rows first; posting is a separate step.', 'nalichno-inventory') . '</p>';
        }
        foreach ($groups as $productId => $numbers) {
            echo '<div class="nalichno-posting-group">';
            $this->productLabel((int) $productId);
            $total = 0;
            $allocations = [];
            foreach ($numbers as $number) {
                $decision = $review['decisions'][$number];
                $total += (int) $decision['quantity'];
                $allocations[$decision['location_id']] = ($allocations[$decision['location_id']] ?? 0) + (int) $decision['quantity'];
            }
            echo '<p>' . esc_html__('Excel rows', 'nalichno-inventory') . ': ' . esc_html(implode(', ', $numbers)) . ' · ' . esc_html__('Physical units', 'nalichno-inventory') . ': <strong>' . esc_html((string) $total) . '</strong></p><ul>';
            foreach ($allocations as $location => $quantity) {
                echo '<li>' . esc_html($this->binLabel((int) $location)) . ': ' . (int) $quantity . '</li>';
            }
            echo '</ul>';
            $pending = array_filter($review['decisions'], static fn ($d) => $d['state'] === 'pending' && ($d['product_id'] === $productId || in_array($productId, $d['candidates'], true)));
            if (isset($review['posted'][$productId])) {
                echo '<p>' . esc_html__('Posted', 'nalichno-inventory') . '</p>';
            } elseif ($pending !== []) {
                echo '<p>' . esc_html__('Resolve the remaining rows for this product before posting.', 'nalichno-inventory') . ' ' . esc_html(implode(', ', array_keys($pending))) . '</p>';
            } elseif ($this->db->scalar('SELECT product_id FROM `' . $this->db->table('balances') . '` WHERE product_id=%d', [$productId]) !== null) {
                echo '<p>' . esc_html__('Opening stock already exists. This import cannot add another opening balance.', 'nalichno-inventory') . '</p>';
            } else {
                try {
                    $product = Catalogue::product((int) $productId);
                    $this->form('post', ['import_id' => $id, 'version' => $review['version'], 'product_id' => $productId, 'woo_fingerprint' => Imports::wooStock($product)]);
                    echo '<p>' . esc_html__('Current WooCommerce stock', 'nalichno-inventory') . ': ' . esc_html($product->get_manage_stock() ? (string) $product->get_stock_quantity() : __('Not quantity managed', 'nalichno-inventory')) . '</p><p><label>' . esc_html__('Count date and reconciliation reference', 'nalichno-inventory') . ' <input name="count_reference" maxlength="255" class="regular-text" required></label></p><p><label><input type="checkbox" name="confirmed" value="1" required> ' . esc_html__('I reviewed this complete product total across all bins, resolved any other rows belonging to it, and reconciled orders and movements since the physical count.', 'nalichno-inventory') . '</label></p>';
                    submit_button(__('Post this opening balance and bin allocations', 'nalichno-inventory'), 'primary', 'submit', false);
                    echo '</form>';
                } catch (StorageException $error) {
                    echo '<p>' . esc_html__('Product identity needs review', 'nalichno-inventory') . '</p>';
                }
            }
            echo '</div>';
        }
        echo '</details>';
    }

    private function form(string $operation, array $fields = [], bool $upload = false): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($upload ? ' enctype="multipart/form-data"' : '') . '>';
        wp_nonce_field('nalichno_import');
        foreach (['action' => 'nalichno_import', 'operation' => $operation, 'key' => wp_generate_uuid4()] + $fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }
    }

    public function action(): void
    {
        if (!Request::isPost() || !current_user_can(Permissions::MANAGE)) {
            wp_die(esc_html__('You do not have permission to change inventory.', 'nalichno-inventory'), '', ['response' => 403]);
        }
        check_admin_referer('nalichno_import');
        $id = self::integer(Request::post('import_id'));
        $row = self::integer(Request::post('row'));
        $notice = 'saved';
        try {
            if ((int) get_option(Schema::OPTION) !== Schema::VERSION) {
                throw new StorageException('schema_incomplete');
            }
            (new Schema($this->db))->verify();
            $operation = Request::post('operation');
            $key = Request::post('key');
            $actor = (int) get_current_user_id();
            $version = self::integer(Request::post('version'));
            if ($operation === 'upload') {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the upload status, server temp path and filename below.
                $file = $_FILES['workbook'] ?? [];
                if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name']) || !is_string($file['name'] ?? null) || strtolower(pathinfo(sanitize_file_name(wp_unslash($file['name'])), PATHINFO_EXTENSION)) !== 'xlsx') {
                    throw new StorageException('invalid_xlsx');
                }
                $id = $this->imports->upload($file['tmp_name'], $key, $actor)['id'];
            } elseif ($operation === 'review') {
                $this->imports->reviewRow($id, $version, $row, Request::post('state'), self::integer(Request::post('product_id')), self::integer(Request::post('location_id')), Request::post('quantity'), Request::post('condition_ok') === '1', Request::textarea('review_note'), $key, $actor);
            } elseif ($operation === 'post') {
                $this->imports->postProduct($id, $version, self::integer(Request::post('product_id')), Request::post('count_reference'), Request::post('woo_fingerprint'), Request::post('confirmed') === '1', $key, $actor);
                $notice = 'posted';
            } else {
                throw new StorageException('invalid_review');
            }
        } catch (StorageException $error) {
            $notice = $error->getMessage();
        } catch (Throwable $error) {
            $notice = 'storage_error';
        }
        wp_safe_redirect(self::url($id, ['row' => $row, 'import_notice' => $notice]) . ($row > 0 ? '#nalichno-review' : ''));
        exit;
    }

    public static function message(string $notice): string
    {
        return match ($notice) {
            'saved' => __('Review saved. No quantities were posted.', 'nalichno-inventory'),
            'posted' => __('Opening stock and bin allocations posted once.', 'nalichno-inventory'),
            'invalid_xlsx', 'xlsx_layout' => __('Use a valid XLSX with the displayed eight-column layout.', 'nalichno-inventory'),
            'xlsx_limit' => __('The workbook exceeds the supported size, row or content limits.', 'nalichno-inventory'),
            'xlsx_extensions' => __('Excel preview requires the PHP ZIP and SimpleXML extensions.', 'nalichno-inventory'),
            'stale_import' => __('This review changed. Reload before saving or posting.', 'nalichno-inventory'),
            'import_posted' => __('Posted source decisions cannot be changed.', 'nalichno-inventory'),
            'review_confirmation' => __('Confirm the exact product, count, condition and reconciliation reference.', 'nalichno-inventory'),
            'incomplete_product' => __('Resolve the remaining rows for this product before posting.', 'nalichno-inventory'),
            'catalogue_changed' => __('Product details changed. Review its rows again.', 'nalichno-inventory'),
            'woo_stock_changed' => __('WooCommerce stock changed. Reload and reconcile the opening count.', 'nalichno-inventory'),
            'opening_exists' => __('Opening stock already exists. This import cannot add another opening balance.', 'nalichno-inventory'),
            'invalid_parent' => __('Select an active bin in an active room.', 'nalichno-inventory'),
            'invalid_quantity' => __('Enter an exact nonnegative whole quantity.', 'nalichno-inventory'),
            default => __('The operation was not confirmed. Reload the review before retrying.', 'nalichno-inventory'),
        };
    }
}
