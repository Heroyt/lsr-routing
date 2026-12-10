<?php

declare(strict_types=1);

namespace Lsr\Core\Routing\Tests\TestCases;

use InvalidArgumentException;
use LogicException;
use Lsr\Core\Routing\Cache\CompiledRouteCache;
use Lsr\Core\Routing\Interfaces\ServiceResolverInterface;
use Lsr\Core\Routing\Router;
use Lsr\Core\Routing\ServiceReference;
use Lsr\Core\Routing\Tests\Mockup\NamedMiddleware;
use Lsr\Enums\RequestMethod;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RouteModuleTest extends TestCase
{
    private const string MODULES = ROOT . 'routes/modules/';

    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void {
        new Router()->unregisterAll();
        unset($GLOBALS['route-module-loads']);
        foreach (array_reverse($this->temporaryPaths) as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
    }

    public function test_module_is_loaded_only_for_requests_under_its_prefix(): void {
        $this->router()->setup();
        self::assertSame(['base' => 1], $GLOBALS['route-module-loads']);

        $params = [];
        self::assertSame('module-page', Router::getRoute(RequestMethod::GET, ['contact'], $params)?->getName());
        self::assertSame(['page' => 'contact'], $params);
        self::assertSame(['base' => 1], $GLOBALS['route-module-loads'], 'Other prefixes must not load modules.');

        $params = [];
        self::assertSame('admin-user', Router::getRoute(RequestMethod::GET, ['', 'admin', 'users', '5'], $params)?->getName());
        self::assertSame(['id' => '5'], $params);
        self::assertNotNull(Router::getRoute(RequestMethod::GET, ['admin', 'reports', 'daily']));
        self::assertSame(['base' => 1, 'admin' => 1], $GLOBALS['route-module-loads']);
    }

    public function test_static_module_routes_win_over_base_parameters_as_without_modules(): void {
        $this->router()->setup();

        self::assertSame('admin-dashboard', Router::getRoute(RequestMethod::GET, ['admin'])?->getName());
    }

    public function test_name_lookup_loads_the_modules_when_the_name_is_unknown(): void {
        $router = $this->router();
        $router->setup();

        self::assertSame('module-home', $router->getRouteByName('module-home')?->getName());
        self::assertSame(['base' => 1], $GLOBALS['route-module-loads']);

        self::assertSame(['admin', 'users', '{id}'], array_values($router->getRouteByName('admin-user')?->getPath() ?? []));
        self::assertNull($router->getRouteByName('missing'));
        self::assertSame(['base' => 1, 'admin' => 1, 'api' => 1], $GLOBALS['route-module-loads']);
    }

    public function test_route_listings_include_every_module(): void {
        $router = $this->router();
        $router->setup();

        self::assertArrayHasKey('api', $router->getAvailableRoutes());
        self::assertArrayHasKey('admin-dashboard', $router->getNamedRoutes());
    }

    public function test_compiled_cache_contains_every_module(): void {
        $directory = sys_get_temp_dir() . '/lsr-routing-' . bin2hex(random_bytes(8));
        mkdir($directory, 0775, true);
        $file = $directory . '/routes.php';
        array_push($this->temporaryPaths, $directory, $file, $file . '.lock', $file . '.failed');
        $cache = new CompiledRouteCache($file);

        $this->router($cache)->setup();
        self::assertSame(['base' => 1, 'admin' => 1, 'api' => 1], $GLOBALS['route-module-loads']);

        $this->router($cache)->setup();
        self::assertSame('api-games', Router::getRoute(RequestMethod::POST, ['api', 'games'])?->getName());
        self::assertSame(['base' => 1, 'admin' => 1, 'api' => 1], $GLOBALS['route-module-loads'], 'The cache serves module routes.');
    }

    public function test_module_route_outside_its_prefix_is_rejected_and_nothing_of_the_module_is_served(): void {
        new Router([self::MODULES . 'base.php'], routeModules: ['shop' => self::MODULES . 'shop.php'])->setup();

        try {
            Router::getRoute(RequestMethod::GET, ['shop']);
            self::fail('The module must be rejected.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('"/elsewhere" is declared in route module "shop"', $exception->getMessage());
        }
        self::assertArrayNotHasKey('shop-home', Router::$namedRoutes);
        self::assertArrayNotHasKey('shop', Router::$availableRoutes);

        $this->expectException(LogicException::class);
        Router::getRoute(RequestMethod::GET, ['shop']); // retried, not served half-loaded
    }

    public function test_failed_module_is_rolled_back_and_retried_by_the_next_request(): void {
        $middleware = new NamedMiddleware('auth');
        $resolver = new class ($middleware) implements ServiceResolverInterface {
            public int $failures = 1;

            public function __construct(private readonly NamedMiddleware $middleware) {
            }

            public function getServiceId(ServiceReference $reference): string {
                return $reference->service;
            }

            public function getService(string $serviceId): object {
                if ($this->failures-- > 0) {
                    throw new RuntimeException('auth backend down');
                }
                return $this->middleware;
            }
        };
        $router = new Router(
            [self::MODULES . 'base.php'],
            serviceResolver: $resolver,
            routeModules: ['secured' => self::MODULES . 'secured.php'],
        );
        $router->setup();

        try {
            Router::getRoute(RequestMethod::GET, ['secured', 'users']);
            self::fail('The first load must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('auth backend down', $exception->getMessage());
        }
        self::assertArrayNotHasKey('secured-users', Router::$namedRoutes);
        self::assertNotContains('secured', array_keys(Router::$availableRoutes));

        $route = Router::getRoute(RequestMethod::GET, ['secured', 'users']);
        self::assertSame('secured-users', $route?->getName());
        self::assertSame([$middleware], $route->getMiddleware());
        self::assertSame('module-page', Router::getRoute(RequestMethod::GET, ['contact'])?->getName());
    }

    public function test_options_asterisk_lists_the_methods_of_every_module(): void {
        $this->router()->setup();

        $route = Router::getRoute(RequestMethod::OPTIONS, ['*']);
        self::assertNotNull($route);
        $allowed = explode(', ', $route->getHandler()()->getHeaderLine('Allow'));
        self::assertContains('POST', $allowed, 'POST exists only in the api module.');
    }

    public function test_numeric_module_prefix_is_accepted(): void {
        $directory = sys_get_temp_dir() . '/lsr-routing-' . bin2hex(random_bytes(8));
        mkdir($directory, 0775, true);
        $file = $directory . '/2024.php';
        file_put_contents(
            $file,
            "<?php\n\$this->get('/2024/results', [\\Lsr\\Core\\Routing\\Tests\\Mockup\\Controllers\\DummyController::class, 'action']);\n",
        );
        array_push($this->temporaryPaths, $directory, $file);
        new Router([self::MODULES . 'base.php'], routeModules: [2024 => $file])->setup();

        self::assertNotNull(Router::getRoute(RequestMethod::GET, ['2024', 'results']));
    }

    public function test_module_prefix_must_be_one_static_segment(): void {
        $this->expectException(InvalidArgumentException::class);
        new Router(routeModules: ['admin/users' => self::MODULES . 'admin.php'])->setup();
    }

    private function router(?CompiledRouteCache $cache = null): Router {
        return new Router(
            [self::MODULES . 'base.php'],
            compiledRouteCache: $cache,
            routeModules: [
                '/admin' => [self::MODULES . 'admin.php'],
                'api' => self::MODULES . 'api.php',
            ],
        );
    }
}
