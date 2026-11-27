<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

/** Local policy; never accepts a plan or cap from an HTTP request. */
final class LocationPolicy
{
    public function __construct(public readonly ?int $binLimit = null)
    {
        if ($binLimit !== null && $binLimit < 0) {
            throw new StorageException('invalid_bin_limit');
        }
    }

    public static function configured(): self
    {
        $limit = defined('NALICHNO_BIN_LIMIT') ? constant('NALICHNO_BIN_LIMIT') : null;
        if ($limit !== null && !is_int($limit)) {
            throw new StorageException('invalid_bin_limit');
        }
        return new self($limit);
    }

    public function assertGrowth(string $kind, int $active, int $adding): void
    {
        $limit = $kind === 'room' ? 1 : $this->binLimit;
        // Existing over-limit structure remains usable. Only growth is blocked.
        if ($adding > 0 && $limit !== null && $active + $adding > $limit) {
            throw new StorageException($kind === 'room' ? 'room_limit' : 'bin_limit');
        }
    }
}
