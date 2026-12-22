<?php

declare(strict_types=1);

/**
 * Worker process for the concurrent route cache compilation test.
 *
 * Usage: php compile-route-cache-worker.php <cache file> <route source> <start file>
 * Waits for the start file, compiles the route cache and exits 0, or exits 2 on any warning or failure.
 */

use Lsr\Core\Routing\Cache\CompiledRouteCache;
use Lsr\Core\Routing\Router;

require __DIR__ . '/../../vendor/autoload.php';

[, $cacheFile, $source, $startFile] = $argv;

set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    fwrite(STDERR, sprintf("%s in %s:%d\n", $message, $file, $line));
    exit(2);
});

$router = new Router([$source], compiledRouteCache: new CompiledRouteCache($cacheFile, routeSources: [$source]));

// Spin until every worker is up, so that they all reach the missing directory together.
while ( ! is_file($startFile)) {
    usleep(100);
}

try {
    $router->setup();
} catch (\Throwable $exception) {
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . "\n");
    exit(2);
}
exit(is_file($cacheFile) ? 0 : 3);
