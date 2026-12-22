<?php

declare(strict_types=1);

namespace Lsr\Core\Routing\Tests\TestCases;

use Lsr\Core\Routing\Cache\CompiledRouteCache;
use Lsr\Core\Routing\Exceptions\RouteCacheCompilationException;
use Lsr\Core\Routing\Interfaces\ServiceResolverInterface;
use Lsr\Core\Routing\Route;
use Lsr\Core\Routing\Router;
use Lsr\Core\Routing\ServiceReference;
use Lsr\Core\Routing\Tests\Mockup\DeprecatingMiddleware;
use Lsr\Core\Routing\Tests\Mockup\NamedMiddleware;
use Lsr\Core\Routing\Tests\Mockup\NamedValidator;
use Lsr\Core\Routing\Tests\Mockup\UnserializableMiddleware;
use Lsr\Enums\RequestMethod;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CompiledRouteCacheTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void {
        Router::$availableRoutes = [];
        Router::$namedRoutes = [];
        unset($GLOBALS['compiled-route-loads']);
        foreach (array_reverse($this->temporaryPaths) as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
    }

    public function test_compiled_cache_hydrates_the_final_matcher_without_reloading_sources(): void {
        $source = ROOT . 'routes/compiled-routes.php';
        $cacheFile = $this->temporaryFile('routes.php');
        $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);

        $router = new Router([$source], compiledRouteCache: $cache);
        $router->setup();

        self::assertFileExists($cacheFile);
        self::assertSame(1, $GLOBALS['compiled-route-loads']);
        $firstMiddleware = $router->getRouteByName('compiled-route')?->getMiddleware()[0] ?? null;
        $secondMiddleware = $router->getRouteByName('compiled-second')?->getMiddleware()[0] ?? null;
        self::assertInstanceOf(NamedMiddleware::class, $firstMiddleware);
        self::assertSame($firstMiddleware, $secondMiddleware);

        $cachedRouter = new Router([$source], compiledRouteCache: $cache);
        $cachedRouter->setup();

        self::assertSame(1, $GLOBALS['compiled-route-loads'], 'A fresh router must use the PHP cache.');
        $cachedFirst = $cachedRouter->getRouteByName('compiled-route');
        $cachedSecond = $cachedRouter->getRouteByName('compiled-second');
        self::assertInstanceOf(Route::class, $cachedFirst);
        self::assertInstanceOf(Route::class, $cachedSecond);
        self::assertSame($cachedFirst->getMiddleware()[0], $cachedSecond->getMiddleware()[0]);
        self::assertInstanceOf(NamedValidator::class, $cachedFirst->paramValidators['id'][0]);
        self::assertIsCallable($cachedRouter->getRouteByName('compiled-closure')?->getHandler());

        $params = [];
        $localized = Router::getRoute(RequestMethod::GET, ['compiled-en', '42'], $params);
        self::assertSame($cachedFirst, $localized);
        self::assertSame(['id' => '42', 'lang' => 'en'], $params);

        $legacyParams = [];
        self::assertNotNull(Router::getRoute(RequestMethod::GET, ['compiled-legacy', '42'], $legacyParams));
    }

    public function test_compiled_cache_hydrates_service_references_through_di(): void {
        $typed = new NamedMiddleware('typed');
        $audit = new NamedMiddleware('audit');
        $validator = new NamedValidator('accept');
        $resolver = $this->createResolver($typed, $audit, $validator);
        $source = ROOT . 'routes/middleware-services.php';
        $cacheFile = $this->temporaryFile('services.php');
        $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);

        (new Router([$source], compiledRouteCache: $cache, serviceResolver: $resolver))->setup();
        $cachedRouter = new Router([$source], compiledRouteCache: $cache, serviceResolver: $resolver);
        $cachedRouter->setup();

        $route = $cachedRouter->getRouteByName('middleware-services');
        self::assertNotNull($route);
        self::assertSame([$typed, $audit], $route->getMiddleware());
        self::assertSame([$validator], $route->paramValidators['id']);
    }

    public function test_malformed_cached_middleware_does_not_replace_live_routes(): void {
        $source = ROOT . 'routes/compiled-routes.php';
        $cacheFile = $this->temporaryFile('malformed.php');
        $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);
        $router = new Router([$source], compiledRouteCache: $cache);
        $router->setup();
        $liveRoutes = $router->getAvailableRoutes();

        $data = require $cacheFile;
        $data['routes'][0]['middleware'] = 'not-an-array';
        file_put_contents($cacheFile, '<?php return ' . var_export($data, true) . ';');

        self::assertFalse($cache->load($router));
        self::assertSame($liveRoutes, $router->getAvailableRoutes());
    }

    public function test_timestamp_checking_detects_new_route_files(): void {
        $directory = $this->temporaryDirectory();
        $cacheFile = $directory . '/routes.php.cache';
        $this->temporaryPaths[] = $cacheFile . '.lock';
        $this->temporaryPaths[] = $cacheFile;
        $firstSource = $directory . '/first.php';
        $this->temporaryPaths[] = $firstSource;
        file_put_contents($firstSource, $this->routeSource('first-cache-route', '/first-cache-route'));

        $cache = new CompiledRouteCache(
            $cacheFile,
            checkTimestamps: true,
            routeSources: [$directory],
        );
        (new Router([$directory], compiledRouteCache: $cache))->setup();

        $secondSource = $directory . '/second.php';
        $this->temporaryPaths[] = $secondSource;
        file_put_contents($secondSource, $this->routeSource('second-cache-route', '/second-cache-route'));

        $router = new Router([$directory], compiledRouteCache: $cache);
        $router->setup();
        self::assertNotNull($router->getRouteByName('second-cache-route'));
    }

    public function test_deprecations_in_route_dependencies_do_not_disable_the_cache(): void {
        $source = ROOT . 'routes/deprecating-routes.php';
        $cacheFile = $this->temporaryFile('deprecating.php');
        $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);

        $deprecations = 0;
        set_error_handler(
            static function () use (&$deprecations): bool {
                $deprecations++;
                return true;
            },
            E_USER_DEPRECATED,
        );
        try {
            (new Router([$source], compiledRouteCache: $cache))->setup();
            self::assertFileExists($cacheFile);
            self::assertFileDoesNotExist($cacheFile . '.failed');

            $cachedRouter = new Router([$source], compiledRouteCache: $cache);
            $cachedRouter->setup();
            $middleware = $cachedRouter->getRouteByName('deprecating')?->getMiddleware()[0] ?? null;
        } finally {
            restore_error_handler();
        }
        self::assertGreaterThan(0, $deprecations, 'The deprecations reach the normal error handler.');
        self::assertInstanceOf(DeprecatingMiddleware::class, $middleware);
        self::assertSame('deprecating', $middleware->name);
    }

    public function test_automatic_compilation_falls_back_for_unserializable_middleware(): void {
        $source = ROOT . 'routes/unserializable-routes.php';
        $cacheFile = $this->temporaryFile('unserializable.php');
        $router = new Router(
            [$source],
            compiledRouteCache: new CompiledRouteCache($cacheFile, routeSources: [$source]),
        );

        $router->setup();
        self::assertNotNull($router->getRouteByName('unserializable'));
        self::assertFileDoesNotExist($cacheFile);

        $this->expectException(RouteCacheCompilationException::class);
        $this->expectExceptionMessage('UnserializableMiddleware');
        $router->compileCache();
    }

    public function test_failed_automatic_compilation_is_not_retried_on_every_setup(): void {
        $source = ROOT . 'routes/unserializable-routes.php';
        $cacheFile = $this->temporaryFile('unserializable-retry.php');
        $this->temporaryPaths[] = $cacheFile . '.failed';
        $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);
        UnserializableMiddleware::$serializeAttempts = 0;

        (new Router([$source], compiledRouteCache: $cache))->setup();
        $router = new Router([$source], compiledRouteCache: $cache);
        $router->setup();

        self::assertSame(1, UnserializableMiddleware::$serializeAttempts);
        self::assertNotNull($router->getRouteByName('unserializable'));
        self::assertFileDoesNotExist($cacheFile);

        $cache->clear();
        (new Router([$source], compiledRouteCache: $cache))->setup();
        self::assertSame(2, UnserializableMiddleware::$serializeAttempts, 'clear() must allow a new attempt.');

        try {
            $router->compileCache();
            self::fail('An explicit compilation must still report the failure.');
        } catch (RouteCacheCompilationException) {
        }
        self::assertSame(3, UnserializableMiddleware::$serializeAttempts, 'Explicit compilation must not be skipped.');
    }

    public function test_failed_compilation_is_retried_after_route_sources_change(): void {
        $directory = $this->temporaryDirectory();
        $source = $directory . '/routes.php';
        $this->temporaryPaths[] = $source;
        copy(ROOT . 'routes/unserializable-routes.php', $source);
        $cacheFile = $directory . '/routes.php.cache';
        $this->temporaryPaths[] = $cacheFile . '.lock';
        $this->temporaryPaths[] = $cacheFile . '.failed';
        $this->temporaryPaths[] = $cacheFile;
        $cache = new CompiledRouteCache($cacheFile, checkTimestamps: true, routeSources: [$source]);
        UnserializableMiddleware::$serializeAttempts = 0;

        (new Router([$source], compiledRouteCache: $cache))->setup();
        (new Router([$source], compiledRouteCache: $cache))->setup();
        self::assertSame(1, UnserializableMiddleware::$serializeAttempts);

        touch($source, time() + 10);
        clearstatcache();
        (new Router([$source], compiledRouteCache: $cache))->setup();
        self::assertSame(2, UnserializableMiddleware::$serializeAttempts);
    }

    public function test_compiling_tolerates_the_cache_directory_appearing_during_mkdir(): void {
        $source = ROOT . 'routes/compiled-routes.php';
        $directory = $this->temporaryDirectory() . '/cache';
        $cacheFile = $directory . '/routes.php';
        $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);
        $router = new Router([$source], compiledRouteCache: $cache);
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        // Another worker creates the directory between the is_dir() check and mkdir().
        $GLOBALS['lsr-route-cache-race'] = $directory;
        try {
            $router->setup();
        } finally {
            restore_error_handler();
            $raceConsumed = ! isset($GLOBALS['lsr-route-cache-race']);
            unset($GLOBALS['lsr-route-cache-race']);
            $this->removeDirectory($directory);
        }

        self::assertTrue($raceConsumed, 'The simulated race must have been triggered.');
        self::assertSame([], $warnings, 'Losing the mkdir() race must not log "File exists".');
    }

    public function test_concurrent_compilers_share_one_cache_without_warnings_or_leftovers(): void {
        $directory = $this->temporaryDirectory();
        $source = $directory . '/routes.src.php';
        file_put_contents($source, $this->routeSource('concurrent-route', '/concurrent-route'));
        $cacheDirectory = $directory . '/missing/cache';
        $cacheFile = $cacheDirectory . '/routes.php';
        $startFile = $directory . '/start';
        $script = ROOT . 'src/compile-route-cache-worker.php';

        $processes = [];
        $pipes = [];
        for ($i = 0; $i < 8; $i++) {
            $process = proc_open(
                [PHP_BINARY, $script, $cacheFile, $source, $startFile],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i],
            );
            self::assertIsResource($process);
            $processes[$i] = $process;
        }
        // Workers poll for the start file once they are bootstrapped; give them time to reach the barrier.
        usleep(500_000);
        touch($startFile);

        $failures = [];
        foreach ($processes as $i => $process) {
            $output = stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            $code = proc_close($process);
            if ($code !== 0) {
                $failures[] = sprintf('worker %d exited %d: %s', $i, $code, trim($output));
            }
        }

        try {
            self::assertSame([], $failures);
            self::assertSame(['.', '..', 'routes.php', 'routes.php.lock'], scandir($cacheDirectory));
            $cache = new CompiledRouteCache($cacheFile, routeSources: [$source]);
            $cachedRouter = new Router([$source], compiledRouteCache: $cache);
            self::assertTrue($cache->load($cachedRouter));
            self::assertNotNull($cachedRouter->getRouteByName('concurrent-route'));
        } finally {
            Router::$availableRoutes = [];
            Router::$namedRoutes = [];
            $this->removeDirectory($cacheDirectory);
            @rmdir(dirname($cacheDirectory));
            @unlink($source);
            @unlink($startFile);
        }
    }

    private function removeDirectory(string $directory): void {
        foreach (glob($directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($directory);
    }

    private function temporaryFile(string $name): string {
        $directory = $this->temporaryDirectory();
        $file = $directory . '/' . $name;
        $this->temporaryPaths[] = $file . '.lock';
        $this->temporaryPaths[] = $file . '.failed';
        $this->temporaryPaths[] = $file;
        return $file;
    }

    private function temporaryDirectory(): string {
        $directory = sys_get_temp_dir() . '/lsr-routing-' . bin2hex(random_bytes(8));
        mkdir($directory, 0775, true);
        $this->temporaryPaths[] = $directory;
        return $directory;
    }

    private function routeSource(string $name, string $path): string {
        return sprintf(
            "<?php\n\n\$this->get('%s', [\\Lsr\\Core\\Routing\\Tests\\Mockup\\Controllers\\DummyController::class, 'action'])->name('%s');\n",
            $path,
            $name,
        );
    }

    private function createResolver(
        NamedMiddleware $typed,
        NamedMiddleware $audit,
        NamedValidator $validator,
    ): ServiceResolverInterface {
        return new class ($typed, $audit, $validator) implements ServiceResolverInterface {
            public function __construct(
                private readonly NamedMiddleware $typed,
                private readonly NamedMiddleware $audit,
                private readonly NamedValidator $validator,
            ) {
            }

            public function getServiceId(ServiceReference $reference): string {
                return $reference->isTypeReference() ? 'middleware.typed' : $reference->service;
            }

            public function getService(string $serviceId): object {
                return match ($serviceId) {
                    'middleware.typed' => $this->typed,
                    'middleware.audit' => $this->audit,
                    'validator.accept' => $this->validator,
                    default => throw new RuntimeException('Unknown test service ' . $serviceId),
                };
            }
        };
    }
}
