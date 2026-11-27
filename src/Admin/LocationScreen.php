<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Catalogue;
use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\Storage\Commands;
use OctavaWMS\WooCommerceInventory\Storage\Database;
use OctavaWMS\WooCommerceInventory\Storage\Locations;
use OctavaWMS\WooCommerceInventory\Storage\LocationPolicy;
use Throwable;

final class LocationScreen
{
    private readonly Locations $locations;

    public function __construct(private readonly Database $db)
    {
        $this->locations = new Locations($db, new Commands($db));
    }

    private static function url(int $id = 0, array $extra = []): string
    {
        return add_query_arg(['page' => 'nalichno-inventory', 'tab' => 'locations', 'location' => $id] + $extra, admin_url('admin.php'));
    }

    private static function label(array $node): string
    {
        $name = $node['name'] === 'Main room' && $node['kind'] === 'room' ? __('Main room', 'nalichno-inventory') : $node['name'];
        return $node['code'] . ($name !== '' ? ' — ' . $name : '');
    }

    public function render(): void
    {
        $rooms = $this->locations->rooms();
        $id = WorkbenchUi::id('location', (int) ($rooms[0]['id'] ?? 0));
        $id = $id ?: (int) ($rooms[0]['id'] ?? 0);
        $node = $this->locations->get($id);
        $room = $node && $node['kind'] === 'bin' ? $this->locations->get((int) $node['parent_id']) : $node;
        $page = WorkbenchUi::page('paged');
        $search = WorkbenchUi::value('q', 100);
        $cap = LocationPolicy::configured()->binLimit;
        echo '<p>' . esc_html__('One room, two levels: Room → Bin. Stock is stored in bins; room totals are summaries.', 'nalichno-inventory') . '</p><p>';
        echo esc_html__('Active rooms', 'nalichno-inventory') . ': <strong>' . (int) $this->locations->activeCount('room') . '/1</strong> · ';
        echo esc_html__('Active bins', 'nalichno-inventory') . ': <strong>' . (int) $this->locations->activeCount('bin') . '</strong> · ';
        echo esc_html__('Bin limit', 'nalichno-inventory') . ': ' . ($cap === null ? esc_html__('Not enforced yet', 'nalichno-inventory') : (int) $cap) . '</p>';
        echo '<div class="nalichno-layout"><nav class="nalichno-tree" aria-label="' . esc_attr__('Warehouse structure', 'nalichno-inventory') . '"><strong>' . esc_html__('Warehouse structure', 'nalichno-inventory') . '</strong><ul>';
        foreach ($rooms as $r) {
            echo '<li><a href="' . esc_url(self::url((int) $r['id'])) . '">' . esc_html(self::label($r)) . '</a>';
            if ((int) $r['active'] !== 1) {
                echo ' (' . esc_html__('Archived', 'nalichno-inventory') . ')';
            }
            if ($room && (int) $r['id'] === (int) $room['id']) {
                echo '<ul>';
                foreach ($this->locations->children((int) $r['id'], $search, $page) as $bin) {
                    echo '<li><a href="' . esc_url(self::url((int) $bin['id'])) . '"' . ($id === (int) $bin['id'] ? ' aria-current="page"' : '') . '>' . esc_html($bin['code']) . '</a></li>';
                }
                echo '</ul>';
            }
            echo '</li>';
        }
        echo '</ul></nav><section class="nalichno-content">';
        echo '<p><a href="' . esc_url(self::url()) . '">' . esc_html__('Warehouse', 'nalichno-inventory') . '</a>';
        if ($room) {
            echo ' / <a href="' . esc_url(self::url((int) $room['id'])) . '">' . esc_html(self::label($room)) . '</a>';
        }
        if ($node && $node['kind'] === 'bin') {
            echo ' / <strong>' . esc_html($node['code']) . '</strong>';
        }
        echo '</p>';
        if ($node) {
            if ($node['kind'] === 'room') {
                $this->bins($node, $search, $page);
            } else {
                $this->stock($node, $page);
            }
            if (current_user_can(Permissions::MANAGE)) {
                echo '<details><summary>' . esc_html__('Edit location', 'nalichno-inventory') . '</summary>';
                $this->editForm($node, $rooms);
                echo '</details>';
                $this->activeForm($node);
            }
        }
        if (current_user_can(Permissions::MANAGE)) {
            if ($room && (int) $room['active'] === 1) {
                echo '<h3>' . esc_html__('Add bin', 'nalichno-inventory') . '</h3>';
                $this->createForm('bin', $room);
                echo '<details><summary>' . esc_html__('Basic workbook locations', 'nalichno-inventory') . '</summary><p>' . esc_html(implode(', ', Locations::BASIC_CODES)) . '</p><p>' . esc_html__('Create missing codes only. Existing names and archived locations are preserved. No stock is imported.', 'nalichno-inventory') . '</p>';
                $this->startForm('basic');
                submit_button(__('Create the 15 basic locations', 'nalichno-inventory'), 'secondary', 'submit', false);
                echo '</form></details>';
            }
            if ($this->locations->activeCount('room') === 0) {
                echo '<h3>' . esc_html__('Add room', 'nalichno-inventory') . '</h3>';
                $this->createForm('room', null);
            }
        }
        echo '</section></div>';
    }

    private function bins(array $room, string $search, int $page): void
    {
        echo '<h3>' . esc_html__('Bins in this room', 'nalichno-inventory') . '</h3>';
        echo '<form method="get"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="locations"><input type="hidden" name="location" value="' . (int) $room['id'] . '"><label>' . esc_html__('Search bins', 'nalichno-inventory') . ' <input name="q" value="' . esc_attr($search) . '" maxlength="100"></label> ';
        submit_button(__('Search', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</form>';
        $rows = $this->locations->children((int) $room['id'], $search, $page);
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Code', 'nalichno-inventory'), __('Name', 'nalichno-inventory'), __('Type', 'nalichno-inventory'), __('Parent', 'nalichno-inventory'), __('Status', 'nalichno-inventory'), __('Physical units', 'nalichno-inventory'), __('Action', 'nalichno-inventory')] as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $bin) {
            $quantity = (int) $this->db->scalar('SELECT COALESCE(SUM(quantity),0) FROM `' . $this->db->table('positions') . '` WHERE location_id=%d', [(int) $bin['id']]);
            echo '<tr><td><a href="' . esc_url(self::url((int) $bin['id'])) . '">' . esc_html($bin['code']) . '</a></td><td>' . esc_html($bin['name']) . '</td><td>' . esc_html__('Bin', 'nalichno-inventory') . '</td><td>' . esc_html($room['code']) . '</td><td>' . esc_html((int) $bin['active'] === 1 ? __('Active', 'nalichno-inventory') : __('Archived', 'nalichno-inventory')) . '</td><td>' . esc_html((string) $quantity) . '</td><td>';
            if (current_user_can(Permissions::MANAGE)) {
                $this->activeForm($bin);
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        $this->pagination((int) $room['id'], $page, count($rows), ['q' => $search]);
        $sum = (int) $this->db->scalar('SELECT COALESCE(SUM(p.quantity),0) FROM `' . $this->db->table('positions') . '` p JOIN `' . $this->db->table('locations') . '` b ON b.id=p.location_id WHERE b.parent_id=%d', [(int) $room['id']]);
        echo '<p>' . esc_html__('Room total (all bins)', 'nalichno-inventory') . ': <strong>' . esc_html((string) $sum) . '</strong>. ' . esc_html__('Unallocated stock is shown separately in Inventory.', 'nalichno-inventory') . '</p>';
    }

    private function stock(array $bin, int $page): void
    {
        echo '<h3>' . esc_html__('Stock in this bin', 'nalichno-inventory') . '</h3><table class="widefat striped"><thead><tr><th>' . esc_html__('Product', 'nalichno-inventory') . '</th><th>' . esc_html__('Physical units', 'nalichno-inventory') . '</th></tr></thead><tbody>';
        $rows = $this->db->rows('SELECT product_id,quantity FROM `' . $this->db->table('positions') . '` WHERE location_id=%d AND quantity>0 ORDER BY product_id LIMIT 50 OFFSET %d', [(int) $bin['id'], ($page - 1) * 50]);
        foreach ($rows as $row) {
            try {
                $label = Catalogue::label(Catalogue::product((int) $row['product_id']));
            } catch (Throwable $error) {
                $label = '#' . (int) $row['product_id'];
            }
            $url = add_query_arg(['page' => 'nalichno-inventory', 'tab' => 'inventory', 'product_id' => (int) $row['product_id']], admin_url('admin.php'));
            echo '<tr><td><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></td><td>' . (int) $row['quantity'] . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($rows === []) {
            echo '<p>' . esc_html__('No stock in this bin.', 'nalichno-inventory') . '</p>';
        }
        $this->pagination((int) $bin['id'], $page, count($rows));
    }

    private function pagination(int $id, int $page, int $count, array $extra = []): void
    {
        if ($page > 1) {
            echo '<a class="button" href="' . esc_url(self::url($id, ['paged' => $page - 1] + $extra)) . '">' . esc_html__('Previous', 'nalichno-inventory') . '</a> ';
        }
        if ($count === 50) {
            echo '<a class="button" href="' . esc_url(self::url($id, ['paged' => $page + 1] + $extra)) . '">' . esc_html__('Next', 'nalichno-inventory') . '</a>';
        }
    }

    private function startForm(string $operation, array $fields = []): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('nalichno_location');
        foreach (['action' => 'nalichno_location', 'operation' => $operation, 'key' => wp_generate_uuid4()] + $fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }
    }

    private function fields(string $code = '', string $name = ''): void
    {
        echo '<p><label>' . esc_html__('Code', 'nalichno-inventory') . ' <input name="code" maxlength="64" required value="' . esc_attr($code) . '"></label></p><p><label>' . esc_html__('Name', 'nalichno-inventory') . ' <input name="name" maxlength="160" value="' . esc_attr($name) . '"></label></p>';
    }

    private function createForm(string $kind, ?array $parent): void
    {
        $this->startForm('create', ['kind' => $kind, 'parent_id' => $parent['id'] ?? '']);
        if ($parent) {
            echo '<p>' . esc_html__('Parent', 'nalichno-inventory') . ': ' . esc_html(self::label($parent)) . '</p>';
        }
        $this->fields();
        submit_button($kind === 'room' ? __('Add room', 'nalichno-inventory') : __('Add bin', 'nalichno-inventory'), 'primary', 'submit', false);
        echo '</form>';
    }

    private function editForm(array $node, array $rooms): void
    {
        $this->startForm('update', ['id' => $node['id'], 'version' => $node['version']]);
        $this->fields($node['code'], $node['name']);
        if ($node['kind'] === 'bin') {
            echo '<p><label>' . esc_html__('Parent', 'nalichno-inventory') . ' <select name="parent_id" required>';
            foreach ($rooms as $room) {
                if ((int) $room['active'] === 1) {
                    echo '<option value="' . (int) $room['id'] . '"' . selected($room['id'], $node['parent_id'], false) . '>' . esc_html(self::label($room)) . '</option>';
                }
            }
            echo '</select></label></p>';
        } else {
            echo '<input type="hidden" name="parent_id" value="">';
        }
        submit_button(__('Save location', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</form>';
    }

    private function activeForm(array $node): void
    {
        $this->startForm('active', ['id' => $node['id'], 'version' => $node['version'], 'active' => (int) $node['active'] === 1 ? 0 : 1]);
        submit_button((int) $node['active'] === 1 ? __('Archive', 'nalichno-inventory') : __('Restore', 'nalichno-inventory'), 'secondary', 'submit', false);
        echo '</form>';
    }
}
