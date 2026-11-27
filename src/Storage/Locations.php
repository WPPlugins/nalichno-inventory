<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

final class Locations
{
    public const BASIC_CODES = ['1-0','1-2','1-3','1-4','1-5','2-0','2-1','2-2','2-3','2-4','2-5','3-0','3-1','3-2','3-3'];
    private readonly LocationPolicy $policy;

    public function __construct(private readonly Database $db, private readonly Commands $commands, ?LocationPolicy $policy = null)
    {
        $this->policy = $policy ?? LocationPolicy::configured();
    }

    public static function validate(string $code, string $name): array
    {
        $code = trim($code);
        $name = trim($name);
        if ($code === '' || !preg_match('//u', $code . $name)
            || preg_match_all('/./us', $code) > 64 || preg_match_all('/./us', $name) > 160
            || preg_match('/[\x00-\x1f\x7f<>]/', $code . $name)) {
            throw new StorageException('invalid_location');
        }
        return ['code' => $code, 'name' => $name];
    }

    /** Compatibility: allocation callers list bins only. */
    public function listing(int $page = 1): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('locations') . "` WHERE kind='bin' ORDER BY code,id LIMIT 50 OFFSET %d", [(max(1, $page) - 1) * 50]);
    }

    public function rooms(): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('locations') . "` WHERE kind='room' ORDER BY code,id");
    }

    public function get(int $id): ?array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('locations') . '` WHERE id=%d', [$id])[0] ?? null;
    }

    public function children(int $parent, string $search = '', int $page = 1): array
    {
        // Literal substring search; wildcard characters are not special.
        return $this->db->rows('SELECT * FROM `' . $this->db->table('locations') . "` WHERE parent_id=%d AND (LOCATE(%s,code)>0 OR LOCATE(%s,name)>0) ORDER BY code,id LIMIT 50 OFFSET %d", [$parent, $search, $search, (max(1, $page) - 1) * 50]);
    }

    public function activeCount(string $kind): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM `' . $this->db->table('locations') . '` WHERE kind=%s AND active=1', [$kind]);
    }

    public function createBasic(string $key, int $actor): array
    {
        return $this->commands->run($key, $actor, 'location.basic', ['codes' => self::BASIC_CODES], function () use ($actor): array {
            $hierarchy = new Hierarchy($this->db);
            $hierarchy->lock();
            $parent = $this->defaultRoom();
            $missing = [];
            foreach (self::BASIC_CODES as $code) {
                $existing = $this->db->rows('SELECT * FROM `' . $this->db->table('locations') . '` WHERE code=%s', [$code]);
                if ($existing === []) {
                    $missing[] = $code;
                } elseif ($existing[0]['kind'] !== 'bin') {
                    throw new StorageException('location_exists');
                }
            }
            $this->policy->assertGrowth('bin', $this->activeCount('bin'), count($missing));
            foreach ($missing as $code) {
                $this->insert($code, '', 'bin', $parent);
            }
            $hierarchy->event($actor, 'location.basic', ['codes_created' => $missing, 'parent_id' => $parent]);
            return ['codes' => self::BASIC_CODES];
        });
    }

    /** Existing callers create a bin in the sole active room. */
    public function create(string $code, string $name, string $key, int $actor): array
    {
        $payload = self::validate($code, $name);
        return $this->commands->run($key, $actor, 'location.create', $payload, function () use ($payload, $actor): array {
            (new Hierarchy($this->db))->lock();
            return $this->createLocked($payload, 'bin', $this->defaultRoom(), $actor);
        });
    }

    public function createNode(string $code, string $name, string $kind, ?int $parent, string $key, int $actor): array
    {
        $payload = self::validate($code, $name) + ['kind' => $kind, 'parent_id' => $parent];
        return $this->commands->run($key, $actor, 'location.create_node', $payload, function () use ($payload, $kind, $parent, $actor): array {
            (new Hierarchy($this->db))->lock();
            return $this->createLocked($payload, $kind, $parent, $actor);
        });
    }

    private function createLocked(array $payload, string $kind, ?int $parent, int $actor): array
    {
        $this->validateParent($kind, $parent);
        $table = $this->db->table('locations');
        if ($this->db->scalar("SELECT id FROM `$table` WHERE code=%s", [$payload['code']]) !== null) {
            throw new StorageException('location_exists');
        }
        $this->policy->assertGrowth($kind, $this->activeCount($kind), 1);
        $id = $this->insert($payload['code'], $payload['name'], $kind, $parent);
        (new Hierarchy($this->db))->event($actor, 'location.create', ['id' => $id, 'code' => $payload['code'], 'name' => $payload['name'], 'kind' => $kind, 'parent_id' => $parent]);
        return ['id' => $id, 'version' => 1];
    }

    private function insert(string $code, string $name, string $kind, ?int $parent): int
    {
        $time = gmdate('Y-m-d H:i:s');
        $this->db->execute('INSERT INTO `' . $this->db->table('locations') . '` (code,name,kind,parent_id,created_at,updated_at) VALUES (%s,%s,%s,' . ($parent === null ? 'NULL' : '%d') . ',%s,%s)', array_merge([$code, $name, $kind], $parent === null ? [] : [$parent], [$time, $time]));
        return (int) $this->db->scalar('SELECT LAST_INSERT_ID()');
    }

    private function defaultRoom(): int
    {
        $rooms = $this->db->rows('SELECT id FROM `' . $this->db->table('locations') . "` WHERE kind='room' AND active=1 AND parent_id IS NULL");
        if (count($rooms) !== 1) {
            throw new StorageException('ambiguous_room');
        }
        return (int) $rooms[0]['id'];
    }

    private function validateParent(string $kind, ?int $parent): void
    {
        if ($kind === 'room' && $parent === null) {
            return;
        }
        $room = $parent !== null && $parent > 0 ? $this->get($parent) : null;
        if ($kind !== 'bin' || !$room || $room['kind'] !== 'room' || $room['parent_id'] !== null || (int) $room['active'] !== 1) {
            throw new StorageException('invalid_parent');
        }
    }

    public function update(int $id, int $version, string $code, string $name, ?int $parent, string $key, int $actor): array
    {
        $payload = self::validate($code, $name) + compact('id', 'version', 'parent');
        return $this->commands->run($key, $actor, 'location.update', $payload, function () use ($id, $version, $payload, $parent, $actor): array {
            $hierarchy = new Hierarchy($this->db);
            $hierarchy->lock();
            $before = $this->locked($id, $version);
            $this->validateParent($before['kind'], $parent);
            $table = $this->db->table('locations');
            if ($this->db->scalar("SELECT id FROM `$table` WHERE code=%s AND id<>%d", [$payload['code'], $id]) !== null) {
                throw new StorageException('location_exists');
            }
            $this->db->execute("UPDATE `$table` SET code=%s,name=%s,parent_id=" . ($parent === null ? 'NULL' : '%d') . ',version=version+1,updated_at=%s WHERE id=%d', array_merge([$payload['code'], $payload['name']], $parent === null ? [] : [$parent], [gmdate('Y-m-d H:i:s'), $id]));
            $hierarchy->event($actor, 'location.update', ['before' => $before, 'after' => $this->get($id)]);
            return ['id' => $id, 'version' => $version + 1];
        });
    }

    private function locked(int $id, int $version): array
    {
        $rows = $this->db->rows('SELECT * FROM `' . $this->db->table('locations') . '` WHERE id=%d FOR UPDATE', [$id]);
        if ($id < 1 || $version < 1 || $rows === [] || (int) $rows[0]['version'] !== $version) {
            throw new StorageException('stale_location');
        }
        return $rows[0];
    }

    public function setActive(int $id, int $version, bool $active, string $key, int $actor): array
    {
        if ($id < 1 || $version < 1) {
            throw new StorageException('invalid_location');
        }
        return $this->commands->run($key, $actor, 'location.active', compact('id', 'version', 'active'), function () use ($id, $version, $active, $actor): array {
            $hierarchy = new Hierarchy($this->db);
            $hierarchy->lock();
            $before = $this->locked($id, $version);
            $table = $this->db->table('locations');
            $positions = $this->db->table('positions');
            if ($active) {
                $this->validateParent($before['kind'], $before['parent_id'] === null ? null : (int) $before['parent_id']);
                $this->policy->assertGrowth($before['kind'], $this->activeCount($before['kind']), (int) $before['active'] === 1 ? 0 : 1);
            } else {
                if ($before['kind'] === 'room' && (int) $this->db->scalar("SELECT COUNT(*) FROM `$table` WHERE parent_id=%d AND active=1", [$id]) > 0) {
                    throw new StorageException('room_has_children');
                }
                if ((int) $this->db->scalar("SELECT COALESCE(SUM(p.quantity),0) FROM `$positions` p LEFT JOIN `$table` l ON l.id=p.location_id WHERE p.location_id=%d OR l.parent_id=%d", [$id, $id]) > 0) {
                    throw new StorageException('location_not_empty');
                }
            }
            $this->db->execute("UPDATE `$table` SET active=%d,version=version+1,updated_at=%s WHERE id=%d", [(int) $active, gmdate('Y-m-d H:i:s'), $id]);
            $hierarchy->event($actor, 'location.active', ['id' => $id, 'before' => (int) $before['active'], 'after' => (int) $active]);
            return ['id' => $id, 'version' => $version + 1];
        });
    }
}
