<?php

declare(strict_types=1);

/**
 * Test seam for the route cache directory race.
 *
 * Function calls inside the `Lsr\Core\Routing\Cache` namespace resolve here first. While `$GLOBALS['lsr-route-cache-race']`
 * names a path, the next `is_dir()` of that path creates the directory and answers "missing": another worker
 * created it between the existence check and `mkdir()`. Otherwise this is a plain `is_dir()`.
 */

namespace Lsr\Core\Routing\Cache;

use function mkdir;

function is_dir(string $filename): bool {
    if (($GLOBALS['lsr-route-cache-race'] ?? null) === $filename) {
        unset($GLOBALS['lsr-route-cache-race']);
        mkdir($filename, 0775, true);
        return false;
    }
    return \is_dir($filename);
}
