<?php

declare(strict_types=1);

namespace Lsr\Core\Routing\Tests\TestCases;

use Lsr\Core\Routing\Cache\CompiledRouteCache;
use Lsr\Core\Routing\Interfaces\ServiceResolverInterface;
use Lsr\Core\Routing\Route;
use Lsr\Core\Routing\Router;
use Lsr\Core\Routing\ServiceReference;
use Lsr\Core\Routing\Tests\Mockup\NamedMiddleware;
use Lsr\Enums\RequestMethod;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class LazyCompiledRouteTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void {
        new Router()->unregisterAll();
        unset($GLOBALS['compiled-route-loads']);
        foreach (array_reverse($this->temporaryPaths) as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
    }

    public function test_compiled_routes_are_initialized_on_first_use(): void {
        $source = ROOT . 'routes/compiled-routes.php';
        $cache = new CompiledRouteCache($this->temporaryFile('lazy.php'), routeSources: [$source]);
        new Router([$source], compiledRouteCache: $cache)->setup();

        $router = new Router([$source], compiledRouteCache: $cache);
        $router->setup();
        $second = $router->getRouteByName('compiled-second');
        $closure = $router->getRouteByName('compiled-closure');
        self::assertInstanceOf(Route::class, $second);
        self::assertInstanceOf(Route::class, $closure);
        self::assertTrue($this->isLazy($second), 'A route without validators waits for its first use.');
        self::assertTrue($this->isLazy($closure));

        $params = [];
        $matched = Router::getRoute(RequestMethod::GET, ['compiled-second'], $params);
        self::assertSame($second, $matched);
        self::assertSame(['compiled-second'], array_values($second->getPath()));
        self::assertFalse($this->isLazy($second));
        self::assertSame('compiled-second', $second->getName());
        self::assertSame($router->getRouteByName('compiled-route')?->getMiddleware(), $second->getMiddleware());
        self::assertTrue($this->isLazy($closure), 'Using one route leaves the other routes untouched.');
    }

    public function test_routes_with_parameter_validators_are_initialized_during_setup(): void {
        $source = ROOT . 'routes/compiled-routes.php';
        $cache = new CompiledRouteCache($this->temporaryFile('validators.php'), routeSources: [$source]);
        new Router([$source], compiledRouteCache: $cache)->setup();

        $router = new Router([$source], compiledRouteCache: $cache);
        $router->setup();
        $route = Router::$namedRoutes['compiled-route'];
        self::assertFalse($this->isLazy($route), 'The matcher needs the validators before any route is used.');

        $params = [];
        self::assertSame($route, Router::getRoute(RequestMethod::GET, ['compiled', '42'], $params));
        self::assertSame(['id' => '42', 'lang' => 'cs'], $params);
    }

    public function test_middleware_services_are_resolved_when_the_route_is_first_used(): void {
        $directory = $this->temporaryDirectory();
        $source = $directory . '/routes.php';
        file_put_contents(
            $source,
            "<?php\n\$this->get('/lazy-service', [\\Lsr\\Core\\Routing\\Tests\\Mockup\\Controllers\\DummyController::class, 'action'])"
            . "->middleware(\$this->serviceRef('middleware.audit'))->name('lazy-service');\n",
        );
        $this->temporaryPaths[] = $source;
        $resolver = $this->countingResolver(new NamedMiddleware('audit'));
        $cache = new CompiledRouteCache($directory . '/cache.php', routeSources: [$source]);
        array_push($this->temporaryPaths, $directory . '/cache.php', $directory . '/cache.php.lock', $directory . '/cache.php.failed');
        new Router([$source], compiledRouteCache: $cache, serviceResolver: $resolver)->setup();
        $resolver->calls = 0;

        $router = new Router([$source], compiledRouteCache: $cache, serviceResolver: $resolver);
        $router->setup();
        self::assertSame(0, $resolver->calls, 'Setup must not resolve services of unused routes.');

        $route = $router->getRouteByName('lazy-service');
        self::assertNotNull($route);
        self::assertSame([$resolver->middleware], $route->getMiddleware());
        self::assertSame(1, $resolver->calls);
    }

    public function test_disabled_lazy_routes_initializes_every_route_during_setup(): void {
        $source = ROOT . 'routes/compiled-routes.php';
        $file = $this->temporaryFile('eager.php');
        new Router([$source], compiledRouteCache: new CompiledRouteCache($file, routeSources: [$source]))->setup();

        $cache = new CompiledRouteCache($file, routeSources: [$source], lazyRoutes: false);
        $router = new Router([$source], compiledRouteCache: $cache);
        $router->setup();

        self::assertSame(1, $GLOBALS['compiled-route-loads'], 'The compiled cache must still be used.');
        foreach ($router->getOwnedRoutes() as $route) {
            self::assertFalse($this->isLazy($route));
        }
    }

    private function isLazy(object $route): bool {
        return new ReflectionClass($route)->isUninitializedLazyObject($route);
    }

    private function countingResolver(NamedMiddleware $middleware): ServiceResolverInterface {
        return new class ($middleware) implements ServiceResolverInterface {
            public int $calls = 0;

            public function __construct(public readonly NamedMiddleware $middleware) {
            }

            public function getServiceId(ServiceReference $reference): string {
                return $reference->service;
            }

            public function getService(string $serviceId): object {
                $this->calls++;
                return $this->middleware;
            }
        };
    }

    private function temporaryFile(string $name): string {
        $file = $this->temporaryDirectory() . '/' . $name;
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
}
