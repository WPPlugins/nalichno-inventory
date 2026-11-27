<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

use RuntimeException;

final class StorageException extends RuntimeException
{
    // Only stable codes cross this boundary. Never surface SQL or database errors.
}
