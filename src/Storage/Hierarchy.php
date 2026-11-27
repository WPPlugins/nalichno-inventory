<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

use Throwable;

final class Hierarchy
{
    public const COLUMNS = "kind varchar(16) NOT NULL DEFAULT 'bin',\nparent_id bigint unsigned NULL";

    public function __construct(private readonly Database $db)
    {
    }

    public static function definitions(): array
    {
        return [
            'structure' => [
                'columns' => ['id', 'version'], 'unique' => [['id']],
                'sql' => "id bigint unsigned NOT NULL,\nversion bigint unsigned NOT NULL DEFAULT 1, PRIMARY KEY (id)",
            ],
            'location_events' => [
                'columns' => ['id', 'actor_id', 'operation', 'details', 'created_at'], 'unique' => [['id']],
                'sql' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                    actor_id bigint unsigned NOT NULL,
                    operation varchar(64) NOT NULL,
                    details longtext NOT NULL,
                    created_at datetime NOT NULL,
                    PRIMARY KEY (id)",
            ],
        ];
    }

    /** Called under the schema advisory lock. DDL steps deliberately tolerate retries. */
    public function install(): void
    {
        foreach (self::definitions() as $name => $definition) {
            $this->db->execute('CREATE TABLE IF NOT EXISTS `' . $this->db->table($name) . '` (' . $definition['sql'] . ') ENGINE=InnoDB ' . $this->db->charset());
        }
        $table = $this->db->table('locations');
        $columns = array_column($this->db->rows("SHOW COLUMNS FROM `$table`"), 'Field');
        foreach (['kind' => "varchar(16) NOT NULL DEFAULT 'bin'", 'parent_id' => 'bigint unsigned NULL'] as $field => $definition) {
            if (!in_array($field, $columns, true)) {
                $this->db->execute("ALTER TABLE `$table` ADD COLUMN `$field` $definition");
            }
        }
        $indexes = array_column($this->db->rows("SHOW INDEX FROM `$table`"), 'Key_name');
        if (!in_array('nalichno_parent', $indexes, true)) {
            $this->db->execute("ALTER TABLE `$table` ADD INDEX nalichno_parent (parent_id,kind,active)");
        }
        (new Schema($this->db))->verifyLayout();
        $this->db->execute('INSERT IGNORE INTO `' . $this->db->table('structure') . '` (id) VALUES (1)');
        $this->db->execute('START TRANSACTION');
        try {
            $this->lock();
            $rooms = $this->db->rows("SELECT * FROM `$table` WHERE kind='room' ORDER BY id FOR UPDATE");
            $orphans = $this->db->rows("SELECT id FROM `$table` WHERE kind='bin' AND parent_id IS NULL ORDER BY id FOR UPDATE");
            $created = false;
            if ($rooms === []) {
                $code = 'MAIN';
                for ($suffix = 1; $this->db->scalar("SELECT id FROM `$table` WHERE code=%s", [$code]) !== null; $suffix++) {
                    $code = 'MAIN-' . $suffix;
                }
                $time = gmdate('Y-m-d H:i:s');
                $this->db->execute("INSERT INTO `$table` (code,name,kind,created_at,updated_at) VALUES (%s,'Main room','room',%s,%s)", [$code, $time, $time]);
                $rooms = [['id' => (int) $this->db->scalar('SELECT LAST_INSERT_ID()'), 'active' => 1]];
                $created = true;
            }
            if ($orphans !== []) {
                if (count($rooms) !== 1 || (int) $rooms[0]['active'] !== 1) {
                    throw new StorageException('ambiguous_room');
                }
                $this->db->execute("UPDATE `$table` SET parent_id=%d,version=version+1,updated_at=%s WHERE kind='bin' AND parent_id IS NULL", [(int) $rooms[0]['id'], gmdate('Y-m-d H:i:s')]);
            }
            if ($created || $orphans !== []) {
                $this->event(function_exists('get_current_user_id') ? (int) get_current_user_id() : 0, 'hierarchy.migrate', ['room_id' => (int) $rooms[0]['id'], 'bin_ids' => array_map('intval', array_column($orphans, 'id')), 'system' => true]);
            }
            $this->verify();
            $this->db->execute('COMMIT');
        } catch (Throwable $error) {
            $this->db->execute('ROLLBACK');
            throw $error;
        }
    }

    /** Every structure write and placement takes this lock inside its transaction. */
    public function lock(): void
    {
        if ($this->db->scalar('SELECT id FROM `' . $this->db->table('structure') . '` WHERE id=1 FOR UPDATE') === null) {
            throw new StorageException('schema_incomplete');
        }
    }

    public function event(int $actor, string $operation, array $details): void
    {
        $this->db->execute('INSERT INTO `' . $this->db->table('location_events') . '` (actor_id,operation,details,created_at) VALUES (%d,%s,%s,%s)', [$actor, $operation, json_encode($details, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s')]);
        $this->db->execute('UPDATE `' . $this->db->table('structure') . '` SET version=version+1 WHERE id=1');
    }

    public function verify(): void
    {
        $table = $this->db->table('locations');
        $invalid = (int) $this->db->scalar("SELECT COUNT(*) FROM `$table` l LEFT JOIN `$table` p ON p.id=l.parent_id
            WHERE l.kind NOT IN ('room','bin') OR (l.kind='room' AND l.parent_id IS NOT NULL)
            OR (l.kind='bin' AND (p.id IS NULL OR p.kind<>'room' OR p.parent_id IS NOT NULL OR (l.active=1 AND p.active<>1)))");
        $roomStock = (int) $this->db->scalar('SELECT COUNT(*) FROM `' . $this->db->table('positions') . "` p JOIN `$table` l ON l.id=p.location_id WHERE l.kind='room'");
        if ($invalid !== 0 || $roomStock !== 0 || $this->db->scalar('SELECT id FROM `' . $this->db->table('structure') . '` WHERE id=1') === null) {
            throw new StorageException('invalid_hierarchy');
        }
    }
}
