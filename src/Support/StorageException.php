<?php
/** Error type for runtime storage that cannot be used. */
declare(strict_types=1);

namespace Tschueller\DevImages\Support;

/**
 * The storage directory or a file in it cannot be created, opened or written. Resource protection lets it pass to the
 * application (503: nothing is generated unprotected); the cache handles it itself and simply does not cache.
 */
final class StorageException extends \RuntimeException
{
}
