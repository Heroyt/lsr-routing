<?php

declare(strict_types=1);

namespace Lsr\Core\Routing\Cache;

use ErrorException;
use Laravel\SerializableClosure\SerializableClosure;
use Lsr\Core\Routing\AliasRoute;
use Lsr\Core\Routing\Domain\Hostname;
use Lsr\Core\Routing\Exceptions\RouteCacheCompilationException;
use Lsr\Core\Routing\Interfaces\RouteParamValidatorInterface;
use Lsr\Core\Routing\LocalizedRoute;
use Lsr\Core\Routing\Route;
use Lsr\Core\Routing\RouteParameter;
use Lsr\Core\Routing\Router;
use Lsr\Core\Routing\ServiceReference;
use Lsr\Core\Routing\Sitemap\SitemapDefinition;
use Lsr\Enums\RequestMethod;
use Lsr\Interfaces\RouteInterface;
use Psr\Http\Server\MiddlewareInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RegexIterator;
use SplObjectStorage;
use Throwable;
use UnexpectedValueException;

/**
 * @phpstan-type CompiledDependency array{type:'service',id:string}|array{type:'object',id:int}
 * @phpstan-type CompiledHandler array{type:'callable',value:string}|array{type:'class_method',class:class-string,method:string}|array{type:'object_method',object:CompiledDependency,method:string}|array{type:'closure',dependency:CompiledDependency}
 * @phpstan-import-type SitemapDefinitionData from SitemapDefinition
 * @phpstan-type CompiledRouteDefinition array{type:'route'|'localized'|'alias',method:string,path:string,name?:string,locale?:?string,domain?:?string,middleware?:list<CompiledDependency>,validators?:array<non-empty-string,list<CompiledDependency>>,localized?:array<string,int>,sitemap?:SitemapDefinitionData|null,meta?:array<string,mixed>|null,parent?:int,redirectTo?:int,handler?:CompiledHandler}
 * @phpstan-type CompiledRoutes array{version:int,manifest:array<string,int|null>,tree:array<array-key,mixed>,domainTrees:array<array-key,array<array-key,mixed>>,domainAliases:array<array-key,string>,routes:array<int,CompiledRouteDefinition>,named:array<string,int>,objects:string}
 */
final class CompiledRouteCache
{
    private const int FORMAT_VERSION = 6;
    /** Route definition fields omitted from the compiled file when they hold these values. */
    private const array DEFINITION_DEFAULTS = [
        'name' => '',
        'locale' => null,
        'domain' => null,
        'middleware' => [],
        'validators' => [],
        'localized' => [],
        'meta' => [],
        'sitemap' => self::UNDECLARED_SITEMAP,
    ];
    /** Suffix of the file recording a failed compilation; Router::setup() checks for it before compiling. */
    private const string FAILURE_SUFFIX = '.failed';
    /** Suffix of the per-writer temporary file a cache is written to before it is renamed into place. */
    private const string TEMPORARY_SUFFIX = '.tmp';
    /** Sitemap export of a route without sitemap declarations (SitemapDefinition::export() key order). */
    private const array UNDECLARED_SITEMAP = ['included' => null, 'name' => null, 'priority' => null, 'changefreq' => null];
    /** @var array<class-string<Route>,ReflectionClass<Route>> */
    private static array $ghostFactories = [];
    /** @var array<string,true>|null */
    private static ?array $methodValues = null;

    /**
     * @param string[] $routeSources
     * @param string[] $controllerSources
     */
    public function __construct(
        public readonly string $file,
        public readonly bool $autoCompile = true,
        public readonly bool $checkTimestamps = false,
        private readonly array $routeSources = [],
        private readonly array $controllerSources = [],
        public readonly bool $lazyRoutes = true,
    ) {
    }

    public function load(Router $router): bool {
        if ( ! is_file($this->file)) {
            $this->forgetStaleFailure();
            return false;
        }

        try {
            $data = require $this->file;
            if ( ! is_array($data) || ($data['version'] ?? null) !== self::FORMAT_VERSION) {
                return false;
            }
            if ($this->checkTimestamps && ($data['manifest'] ?? null) !== $this->createSourceManifest()) {
                return false;
            }
            $this->hydrate($router, $data);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Compile the router's live route graph into the cache file.
     *
     * A failure is recorded next to the cache file (`<file>.failed`), so Router::setup() stops retrying the
     * automatic compilation on every request. A successful compile or clear() removes the record; with
     * checkTimestamps, a change of the route sources removes it too.
     */
    public function compile(Router $router): void {
        try {
            $data = $this->encode($router);
            $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($data, true) . ";\n";
            $this->writeAtomically($contents);
        } catch (RouteCacheCompilationException $exception) {
            $this->recordFailure($exception);
            throw $exception;
        }
        if (is_file($this->file . self::FAILURE_SUFFIX)) {
            @unlink($this->file . self::FAILURE_SUFFIX);
        }
    }

    public function clear(): void {
        if ( ! is_dir(dirname($this->file))) {
            return;
        }

        $lock = fopen($this->file . '.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RouteCacheCompilationException(sprintf('Unable to lock route cache "%s".', $this->file));
        }

        try {
            $stale = glob($this->file . '.*' . self::TEMPORARY_SUFFIX) ?: [];
            foreach ([$this->file, $this->file . '.tmp', $this->file . self::FAILURE_SUFFIX, ...$stale] as $file) {
                if (is_file($file) && ! unlink($file)) {
                    throw new RouteCacheCompilationException(sprintf('Unable to remove route cache file "%s".', $file));
                }
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($this->file, true);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function recordFailure(RouteCacheCompilationException $exception): void {
        if ( ! is_dir(dirname($this->file))) {
            return;
        }
        $record = [
            'version' => self::FORMAT_VERSION,
            'manifest' => $this->checkTimestamps ? $this->createSourceManifest() : null,
            'error' => $exception->getMessage(),
        ];
        $marker = $this->file . self::FAILURE_SUFFIX;
        $temporary = $this->temporaryFileName();
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($record, true) . ";\n";
        if (@file_put_contents($temporary, $contents) === strlen($contents) && @rename($temporary, $marker)) {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($marker, true);
            }
            return;
        }
        @unlink($temporary);
    }

    /**
     * Drop a failure record that no longer describes the current route sources or cache format.
     */
    private function forgetStaleFailure(): void {
        $marker = $this->file . self::FAILURE_SUFFIX;
        if ( ! is_file($marker)) {
            return;
        }
        try {
            $record = require $marker;
            $stale = ! is_array($record)
                || ($record['version'] ?? null) !== self::FORMAT_VERSION
                || ($this->checkTimestamps && ($record['manifest'] ?? null) !== $this->createSourceManifest());
        } catch (Throwable) {
            $stale = true;
        }
        if ($stale) {
            @unlink($marker);
        }
    }

    /**
     * @return CompiledRoutes
     */
    private function encode(Router $router): array {
        /** @var SplObjectStorage<Route,int> $routeIds */
        $routeIds = new SplObjectStorage();
        /** @var list<Route> $routes */
        $routes = [];

        $registerRoute = null;
        $registerRoute = function (RouteInterface $route) use (&$registerRoute, $routeIds, &$routes): int {
            if ( ! $route instanceof Route) {
                throw new RouteCacheCompilationException(
                    sprintf('Route cache cannot compile custom route type %s.', $route::class),
                );
            }
            if ($routeIds->offsetExists($route)) {
                return $routeIds[$route];
            }

            $id = count($routes);
            $routeIds[$route] = $id;
            $routes[] = $route;

            if ($route instanceof LocalizedRoute) {
                $registerRoute($route->parent);
            } elseif ($route instanceof AliasRoute) {
                $registerRoute($route->redirectTo);
            }
            foreach ($route->localizedRoutes as $localizedRoute) {
                $registerRoute($localizedRoute);
            }

            return $id;
        };

        $tree = $this->encodeBranch($router->getAvailableRoutes(), $registerRoute);
        $domainTrees = [];
        foreach ($router->getDomainRoutes() as $domain => $domainTree) {
            $domainTrees[$domain] = $this->encodeBranch($domainTree, $registerRoute);
        }
        $named = [];
        foreach ($router->getNamedRoutes() as $name => $route) {
            $named[$name] = $registerRoute($route);
        }

        /** @var SplObjectStorage<object,int> $objectIds */
        $objectIds = new SplObjectStorage();
        /** @var list<object> $objects */
        $objects = [];
        /** @var array<int,list<string>> $objectContexts */
        $objectContexts = [];
        $routeData = [];
        foreach ($routes as $id => $route) {
            $context = $route->getMethod()->value . ' /' . implode('/', $route->getPath());
            $definition = [
                'type' => match (true) {
                    $route instanceof LocalizedRoute => 'localized',
                    $route instanceof AliasRoute => 'alias',
                    $route::class === Route::class => 'route',
                    default => throw new RouteCacheCompilationException(
                        sprintf('Route cache cannot compile route type %s at %s.', $route::class, $context),
                    ),
                },
                'method' => $route->getMethod()->value,
                'path' => $route->getReadable(),
                'name' => $route->getName(),
                'locale' => $route->getLocale(),
                'domain' => $route->getDomain(),
                'middleware' => [],
                'validators' => [],
                'localized' => [],
            ];
            // Keep the Router's inclusion policy out of the cache. Group defaults
            // are flattened, but an unspecified inclusion decision remains null.
            $definition['sitemap'] = $route instanceof LocalizedRoute || $route instanceof AliasRoute
                ? null
                : $route->exportSitemapDefinition();
            $definition['meta'] = $route instanceof LocalizedRoute ? null : $route->getMeta();

            if ($route instanceof LocalizedRoute) {
                $definition['parent'] = $registerRoute($route->parent);
            } elseif ($route instanceof AliasRoute) {
                $definition['redirectTo'] = $registerRoute($route->redirectTo);
            } else {
                $definition['handler'] = $this->encodeHandler(
                    $route->getCacheHandler(),
                    $router,
                    $objectIds,
                    $objects,
                    $objectContexts,
                    $context,
                );
            }

            foreach ($route->getResolvedMiddlewareDefinitions() as $middleware) {
                $definition['middleware'][] = $this->encodeDependency(
                    $middleware,
                    $router,
                    $objectIds,
                    $objects,
                    $objectContexts,
                    $context . ' middleware',
                );
            }
            foreach ($route->getParamValidatorDefinitions() as $name => $validators) {
                foreach ($validators as $validator) {
                    $definition['validators'][$name][] = $this->encodeDependency(
                        $validator,
                        $router,
                        $objectIds,
                        $objects,
                        $objectContexts,
                        $context . ' parameter ' . $name,
                    );
                }
            }
            foreach ($route->localizedRoutes as $locale => $localizedRoute) {
                $definition['localized'][$locale] = $registerRoute($localizedRoute);
            }
            // Omit fields that hold their default value; hydrate() reads them with the same defaults.
            foreach (self::DEFINITION_DEFAULTS as $field => $default) {
                if (array_key_exists($field, $definition) && $definition[$field] === $default) {
                    unset($definition[$field]);
                }
            }
            $routeData[$id] = $definition;
        }

        $serializedObjects = $this->serializeObjectPool($objects, $objectContexts);

        return [
            'version' => self::FORMAT_VERSION,
            'manifest' => $this->createSourceManifest(),
            'tree' => $tree,
            'domainTrees' => $domainTrees,
            'domainAliases' => $router->getDomainAliases(),
            'routes' => $routeData,
            'named' => $named,
            'objects' => $serializedObjects,
        ];
    }

    /**
     * Compact matcher branch: ['a', children]; a child route is its int ID and a child parameter is
     * ['p', name, optional, default, branch]. decodeBranch() reverses it.
     *
     * @param array<array-key,mixed> $node
     * @param callable(RouteInterface):int $routeId
     * @return array{0:'a',1:array<string,mixed>}
     */
    private function encodeBranch(array $node, callable $routeId): array {
        $children = [];
        foreach ($node as $key => $child) {
            $children[(string) $key] = $this->encodeNode($child, $routeId);
        }
        return ['a', $children];
    }

    /**
     * @param callable(RouteInterface):int $routeId
     * @return int|array{0:'a',1:array<string,mixed>}|array{0:'p',1:string,2:bool,3:?string,4:array{0:'a',1:array<string,mixed>}}
     */
    private function encodeNode(mixed $node, callable $routeId): int|array {
        if ($node instanceof RouteInterface) {
            return $routeId($node);
        }
        if ($node instanceof RouteParameter) {
            return ['p', $node->name, $node->optional, $node->default, $this->encodeBranch($node->routes, $routeId)];
        }
        if ( ! is_array($node)) {
            throw new RouteCacheCompilationException(
                sprintf('Route cache encountered unsupported matcher node %s.', get_debug_type($node)),
            );
        }
        return $this->encodeBranch($node, $routeId);
    }

    /**
     * @param string|array{0:class-string|object,1:string}|SerializableClosure $handler
     * @param SplObjectStorage<object,int>                                    $objectIds
     * @param list<object>                                                     $objects
     * @param array<int,list<string>>                                          $objectContexts
     * @return CompiledHandler
     */
    private function encodeHandler(
        string|array|SerializableClosure $handler,
        Router $router,
        SplObjectStorage $objectIds,
        array &$objects,
        array &$objectContexts,
        string $context,
    ): array {
        if (is_string($handler)) {
            return ['type' => 'callable', 'value' => $handler];
        }
        if ($handler instanceof SerializableClosure) {
            return [
                'type' => 'closure',
                'dependency' => $this->encodeDependency(
                    $handler,
                    $router,
                    $objectIds,
                    $objects,
                    $objectContexts,
                    $context . ' handler',
                ),
            ];
        }
        if (is_string($handler[0])) {
            return ['type' => 'class_method', 'class' => $handler[0], 'method' => $handler[1]];
        }
        return [
            'type' => 'object_method',
            'object' => $this->encodeDependency(
                $handler[0],
                $router,
                $objectIds,
                $objects,
                $objectContexts,
                $context . ' handler',
            ),
            'method' => $handler[1],
        ];
    }

    /**
     * @param MiddlewareInterface|RouteParamValidatorInterface|SerializableClosure|object|ServiceReference $dependency
     * @param SplObjectStorage<object,int> $objectIds
     * @param list<object>                  $objects
     * @param array<int,list<string>>       $objectContexts
     * @return CompiledDependency
     */
    private function encodeDependency(
        object $dependency,
        Router $router,
        SplObjectStorage $objectIds,
        array &$objects,
        array &$objectContexts,
        string $context,
    ): array {
        if ($dependency instanceof ServiceReference) {
            return ['type' => 'service', 'id' => $router->getServiceId($dependency)];
        }
        if ( ! $objectIds->offsetExists($dependency)) {
            $id = count($objects);
            $objectIds[$dependency] = $id;
            $objects[] = $dependency;
        } else {
            $id = $objectIds[$dependency];
        }
        $objectContexts[$id][] = $context;
        return ['type' => 'object', 'id' => $id];
    }

    /**
     * @param list<object>            $objects
     * @param array<int,list<string>> $contexts
     */
    private function serializeObjectPool(array $objects, array $contexts): string {
        $errors = [];
        foreach ($objects as $id => $object) {
            try {
                $this->serializeValue([$object]);
            } catch (Throwable $exception) {
                $errors[] = sprintf(
                    '%s used by %s: %s',
                    $object::class,
                    implode(', ', array_unique($contexts[$id] ?? ['unknown route'])),
                    $exception->getMessage(),
                );
            }
        }
        if ($errors !== []) {
            throw new RouteCacheCompilationException(
                "Route cache cannot serialize these route dependencies:\n- " . implode("\n- ", $errors),
            );
        }

        try {
            return $this->serializeValue($objects);
        } catch (Throwable $exception) {
            throw new RouteCacheCompilationException(
                'Unable to serialize the route dependency object pool: ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    private function serializeValue(mixed $value): string {
        return $this->failOnErrors(static fn (): string => serialize($value));
    }

    /**
     * Run $callback with every PHP error turned into an exception, except deprecations: those go to the error handler
     * that was active before (or PHP's own), because a dependency using an API that a newer PHP deprecates must not
     * make the route cache fail.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function failOnErrors(callable $callback): mixed {
        $previous = null;
        $previous = set_error_handler(
            static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
                if ($severity !== E_DEPRECATED && $severity !== E_USER_DEPRECATED) {
                    throw new ErrorException($message, 0, $severity, $file, $line);
                }
                return $previous !== null && $previous($severity, $message, $file, $line) !== false;
            },
        );
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Rebuild the router from compiled data.
     *
     * Every route is created as a lazy ghost (PHP 8.4 lazy objects): the matcher tree, named routes and route
     * relations hold the final objects, but a route's state is rebuilt only when it is first used (matched,
     * linked, inspected). Routes with parameter validators are initialized right away, because the matcher
     * needs their validators. With $lazyRoutes disabled every route is initialized before load() returns.
     * Route definitions are validated up front in both modes, so a malformed cache never replaces live routes.
     *
     * @param array<array-key,mixed> $data
     */
    private function hydrate(Router $router, array $data): void {
        $objects = $this->unserializeObjectPool($data['objects'] ?? null);
        $definitions = $this->decodeRouteDefinitions($data['routes'] ?? null);
        $routeDomains = $this->validateRouteDefinitions($definitions, $objects);

        /** @var array<int,Route> $routes */
        $routes = [];
        /** @var array<int,int> $idsByObject route ID by spl_object_id() of its ghost */
        $idsByObject = [];
        $initializer = function (Route $route) use (&$idsByObject, &$routes, $definitions, $routeDomains, $objects, $router): void {
            $id = $idsByObject[spl_object_id($route)];
            $this->initializeRoute($route, $definitions[$id], $routes, $routeDomains[$id], $objects, $router);
        };
        $eager = [];
        foreach ($definitions as $id => $definition) {
            $class = match ($definition['type']) {
                'localized' => LocalizedRoute::class,
                'alias' => AliasRoute::class,
                default => Route::class,
            };
            self::$ghostFactories[$class] ??= new ReflectionClass($class);
            $route = self::$ghostFactories[$class]->newLazyGhost($initializer);
            $idsByObject[spl_object_id($route)] = $id;
            $routes[$id] = $route;
            if ( ! $this->lazyRoutes || ! empty($definition['validators'])) {
                $eager[] = $id;
            }
        }

        $tree = $this->decodeBranch($data['tree'] ?? null, $routes, $routeDomains, null);
        $domainTrees = [];
        foreach ($this->decodeArray($data['domainTrees'] ?? null) as $domain => $definition) {
            $domain = $this->decodeDomain((string) $domain);
            $domainTrees[$domain] = $this->decodeBranch($definition, $routes, $routeDomains, $domain);
        }
        $domainAliases = [];
        foreach ($this->decodeArray($data['domainAliases'] ?? null) as $alias => $domain) {
            $alias = (string) $alias;
            if ($alias === '') {
                throw new UnexpectedValueException('A compiled domain alias is invalid.');
            }
            $domainAliases[$alias] = $this->decodeDomain($domain);
        }
        $named = [];
        foreach ($this->decodeArray($data['named'] ?? []) as $name => $id) {
            if ( ! is_int($id) || ! isset($routes[$id])) {
                throw new UnexpectedValueException('A compiled named route reference is invalid.');
            }
            $named[(string) $name] = $routes[$id];
        }

        ksort($routes);
        $router->restoreCompiledRoutes($tree, $named, array_values($routes), $domainTrees, $domainAliases, attachRoutes: false);
        try {
            foreach ($eager as $id) {
                self::$ghostFactories[$routes[$id]::class]->initializeLazyObject($routes[$id]);
            }
        } catch (Throwable $exception) {
            // Leave no half-restored routes behind; Router::setup() falls back to the live sources.
            $router->unregisterAll();
            throw $exception;
        }
    }

    /**
     * Lazy-ghost initializer body: rebuild one route exactly as the eager hydration did and attach it.
     *
     * @param array<array-key,mixed> $definition validated by validateRouteDefinitions()
     * @param array<int,Route>       $routes
     * @param list<object>           $objects
     */
    private function initializeRoute(
        Route $route,
        array $definition,
        array $routes,
        ?string $domain,
        array $objects,
        Router $router,
    ): void {
        $method = RequestMethod::from($this->decodeString($definition['method'] ?? ''));
        if ($route instanceof LocalizedRoute) {
            $parentId = $definition['parent'] ?? null;
            assert(is_int($parentId)); // validated by validateRouteDefinitions()
            $route->__construct($method, $this->decodeString($definition['locale'] ?? ''), $routes[$parentId]);
        } elseif ($route instanceof AliasRoute) {
            $targetId = $definition['redirectTo'] ?? null;
            assert(is_int($targetId)); // validated by validateRouteDefinitions()
            $route->__construct($method, $routes[$targetId]);
        } else {
            // Same handler types as Route::create().
            /** @phpstan-ignore argument.type */
            $route->__construct($method, $this->decodeHandler($definition['handler'] ?? null, $objects));
        }
        $route->restoreCompiledPath($this->decodeString($definition['path'] ?? ''));
        $route->setName($this->decodeString($definition['name'] ?? ''));
        if ( ! $route instanceof LocalizedRoute) {
            $route->restoreDomain($domain);
            $metadata = $definition['meta'] ?? [];
            if (is_array($metadata) && $metadata !== []) { // A route without metadata already reports [].
                $route->restoreMeta($metadata);
            }
        }
        if ( ! $route instanceof LocalizedRoute && ! $route instanceof AliasRoute) {
            $sitemap = $definition['sitemap'] ?? self::UNDECLARED_SITEMAP;
            // A route without sitemap declarations exports only nulls; a fresh definition is identical.
            if (is_array($sitemap) && $sitemap !== self::UNDECLARED_SITEMAP) {
                $route->restoreSitemapDefinition($sitemap);
            }
        }
        foreach ($this->decodeArray($definition['middleware'] ?? []) as $dependency) {
            $route->middleware($this->decodeDependency($dependency, $objects, $router, MiddlewareInterface::class));
        }
        foreach ($this->decodeArray($definition['validators'] ?? []) as $name => $validators) {
            $name = (string) $name;
            assert($name !== '');
            foreach ($this->decodeArray($validators) as $dependency) {
                $route->param($name, $this->decodeDependency($dependency, $objects, $router, RouteParamValidatorInterface::class));
            }
        }
        $localized = [];
        foreach ($this->decodeArray($definition['localized'] ?? []) as $locale => $localizedId) {
            assert(is_int($localizedId)); // validated by validateRouteDefinitions()
            $localized[(string) $locale] = $routes[$localizedId];
        }
        $locale = isset($definition['locale']) && is_string($definition['locale']) ? $definition['locale'] : null;
        if ($localized !== [] || $route->localizedRoutes !== [] || $route->locale !== $locale) {
            $route->restoreLocalization($locale, $localized);
        }
        $route->setRouter($router);
    }

    /**
     * Validate the structure of every route definition without building routes or resolving services.
     *
     * @param array<int,array<array-key,mixed>> $definitions
     * @param list<object>                      $objects
     * @return array<int,?string> domain of each route, by route ID
     */
    private function validateRouteDefinitions(array $definitions, array $objects): array {
        $domains = [];
        $methods = self::$methodValues ??= array_fill_keys(array_map(static fn (RequestMethod $m) => $m->value, RequestMethod::cases()), true);
        foreach ($definitions as $id => $definition) {
            $type = $definition['type'] ?? null;
            if ($type !== 'route' && $type !== 'localized' && $type !== 'alias') {
                throw new UnexpectedValueException('Unknown compiled route type.');
            }
            $method = $definition['method'] ?? null;
            if ( ! is_string($method) || ! isset($methods[$method])) {
                throw new UnexpectedValueException('A compiled route method is invalid.');
            }
            if (
                ! is_string($definition['path'] ?? null)
                || ! is_string($definition['name'] ?? '')
                || ! is_string($definition['locale'] ?? '')
            ) {
                throw new UnexpectedValueException('A compiled route field must be a string.');
            }
            $domains[$id] = isset($definition['domain']) ? $this->decodeDomain($definition['domain']) : null;
            if ($type === 'route') {
                $handler = $definition['handler'] ?? null;
                // Fast path for the common [Controller::class, 'method'] handler.
                if (
                    ! is_array($handler)
                    || ($handler['type'] ?? null) !== 'class_method'
                    || ! is_string($handler['class'] ?? null)
                    || $handler['class'] === ''
                    || ! is_string($handler['method'] ?? null)
                ) {
                    $this->validateHandler($handler, $objects);
                }
            } else {
                $reference = $definition[$type === 'localized' ? 'parent' : 'redirectTo'] ?? null;
                if ( ! is_int($reference) || ! isset($definitions[$reference]) || $reference === $id) {
                    throw new UnexpectedValueException('A compiled route relationship is invalid.');
                }
                if ($type === 'localized' && ! is_string($definition['locale'] ?? null)) {
                    throw new UnexpectedValueException('A compiled localized route locale is invalid.');
                }
            }
            if (isset($definition['middleware'])) {
                foreach ($this->decodeArray($definition['middleware']) as $dependency) {
                    $this->validateDependency($dependency, $objects, MiddlewareInterface::class);
                }
            }
            if (isset($definition['validators'])) {
                foreach ($this->decodeArray($definition['validators']) as $name => $validators) {
                    if ((string) $name === '') {
                        throw new UnexpectedValueException('A compiled route parameter name must not be empty.');
                    }
                    foreach ($this->decodeArray($validators) as $dependency) {
                        $this->validateDependency($dependency, $objects, RouteParamValidatorInterface::class);
                    }
                }
            }
            if (isset($definition['localized'])) {
                foreach ($this->decodeArray($definition['localized']) as $localizedId) {
                    if ( ! is_int($localizedId) || ! isset($definitions[$localizedId])) {
                        throw new UnexpectedValueException('A compiled localized route reference is invalid.');
                    }
                }
            }
            if (isset($definition['meta']) && ! is_array($definition['meta'])) {
                throw new UnexpectedValueException('Compiled route metadata is invalid.');
            }
            if (isset($definition['sitemap']) && ! is_array($definition['sitemap'])) {
                throw new UnexpectedValueException('Compiled sitemap metadata is invalid.');
            }
        }

        // Parent and alias chains must end in a plain route; a localized route shares its parent's domain.
        $count = count($definitions);
        foreach ($definitions as $id => $definition) {
            $current = $definition;
            for ($steps = 0; $current['type'] !== 'route'; $steps++) {
                if ($steps >= $count) {
                    throw new UnexpectedValueException('Compiled route relationships contain an unresolved cycle.');
                }
                /** @var int $next validated above */
                $next = $current[$current['type'] === 'localized' ? 'parent' : 'redirectTo'];
                $current = $definitions[$next];
            }
            if ($definition['type'] === 'localized') {
                /** @var int $parentId validated above */
                $parentId = $definition['parent'];
                if ($domains[$id] !== $domains[$parentId]) {
                    throw new UnexpectedValueException('A compiled localized route domain differs from its parent.');
                }
            }
        }
        return $domains;
    }

    /**
     * @param list<object> $objects
     */
    private function validateHandler(mixed $definition, array $objects): void {
        if ( ! is_array($definition)) {
            throw new UnexpectedValueException('A compiled route handler is invalid.');
        }
        match ($definition['type'] ?? null) {
            'callable' => $this->decodeCallableString($definition['value'] ?? null),
            'class_method' => [$this->decodeClassString($definition['class'] ?? null), $this->decodeString($definition['method'] ?? '')],
            'object_method' => [$this->decodeObjectDependency($definition['object'] ?? null, $objects), $this->decodeString($definition['method'] ?? '')],
            'closure' => $this->decodeObjectDependency($definition['dependency'] ?? null, $objects) instanceof SerializableClosure
                ?: throw new UnexpectedValueException('A compiled closure handler has an invalid object.'),
            default => throw new UnexpectedValueException('Unknown compiled route handler type.'),
        };
    }

    /**
     * @param list<object> $objects
     * @param class-string $expectedType
     */
    private function validateDependency(mixed $definition, array $objects, string $expectedType): void {
        if ( ! is_array($definition)) {
            throw new UnexpectedValueException('A compiled route dependency is invalid.');
        }
        if (($definition['type'] ?? null) === 'service') {
            $this->decodeString($definition['id'] ?? null);
            return;
        }
        $object = $this->decodeObjectDependency($definition, $objects);
        if ( ! $object instanceof $expectedType) {
            throw new UnexpectedValueException(
                sprintf('A compiled route dependency must implement %s; got %s.', $expectedType, $object::class),
            );
        }
    }

    private function decodeDomain(mixed $value): string {
        $domain = $this->decodeString($value);
        if (Hostname::normalize($domain) !== $domain) {
            throw new UnexpectedValueException('A compiled domain must be a normalized hostname.');
        }
        return $domain;
    }

    /**
     * @return array<int,array<array-key,mixed>>
     */
    private function decodeRouteDefinitions(mixed $definitions): array {
        $definitions = $this->decodeArray($definitions);
        foreach ($definitions as $id => $definition) {
            if ( ! is_int($id) || ! is_array($definition)) {
                throw new UnexpectedValueException('A compiled route definition or ID is invalid.');
            }
        }
        /** @var array<int,array<array-key,mixed>> $definitions */
        return $definitions;
    }

    /** @return array<array-key,mixed> */
    private function decodeArray(mixed $value): array {
        if ( ! is_array($value)) {
            throw new UnexpectedValueException('A compiled route field must be an array.');
        }
        return $value;
    }

    private function decodeString(mixed $value): string {
        if ( ! is_string($value)) {
            throw new UnexpectedValueException('A compiled route field must be a string.');
        }
        return $value;
    }

    /** @return callable-string */
    private function decodeCallableString(mixed $value): string {
        if ( ! is_string($value) || ! is_callable($value)) {
            throw new UnexpectedValueException('A compiled route handler is not callable.');
        }
        return $value;
    }

    /** @return class-string */
    private function decodeClassString(mixed $value): string {
        if ( ! is_string($value) || $value === '') {
            throw new UnexpectedValueException('A compiled route handler class is invalid.');
        }
        // Restoring routes must not autoload their controllers before dispatch.
        /** @var class-string $value */
        return $value;
    }

    /**
     * @param list<object> $objects
     * @return callable|array{0:class-string|object,1:string}
     */
    private function decodeHandler(mixed $definition, array $objects): callable|array {
        if ( ! is_array($definition)) {
            throw new UnexpectedValueException('A compiled route handler is invalid.');
        }
        return match ($definition['type'] ?? null) {
            'callable' => $this->decodeCallableString($definition['value'] ?? null),
            'class_method' => [
                $this->decodeClassString($definition['class'] ?? null),
                $this->decodeString($definition['method'] ?? ''),
            ],
            'object_method' => [
                $this->decodeObjectDependency($definition['object'] ?? null, $objects),
                $this->decodeString($definition['method'] ?? ''),
            ],
            'closure' => $this->decodeClosure($definition['dependency'] ?? null, $objects),
            default => throw new UnexpectedValueException('Unknown compiled route handler type.'),
        };
    }

    /**
     * @param list<object> $objects
     */
    private function decodeClosure(mixed $definition, array $objects): callable {
        $closure = $this->decodeObjectDependency($definition, $objects);
        if ( ! $closure instanceof SerializableClosure) {
            throw new UnexpectedValueException('A compiled closure handler has an invalid object.');
        }
        return $closure->getClosure();
    }

    /**
     * @template T of object
     * @param list<object> $objects
     * @param class-string<T> $expectedType
     * @return T
     */
    private function decodeDependency(mixed $definition, array $objects, Router $router, string $expectedType): object {
        if ( ! is_array($definition)) {
            throw new UnexpectedValueException('A compiled route dependency is invalid.');
        }
        if (($definition['type'] ?? null) === 'service') {
            return $router->resolveServiceId($this->decodeString($definition['id'] ?? ''), $expectedType);
        }
        $object = $this->decodeObjectDependency($definition, $objects);
        if ( ! $object instanceof $expectedType) {
            throw new UnexpectedValueException(
                sprintf('A compiled route dependency must implement %s; got %s.', $expectedType, $object::class),
            );
        }
        return $object;
    }

    /**
     * @param list<object> $objects
     */
    private function decodeObjectDependency(mixed $definition, array $objects): object {
        if ( ! is_array($definition) || ($definition['type'] ?? null) !== 'object') {
            throw new UnexpectedValueException('A compiled object dependency is invalid.');
        }
        $id = $definition['id'] ?? null;
        if ( ! is_int($id) || ! isset($objects[$id])) {
            throw new UnexpectedValueException('A compiled object dependency ID is invalid.');
        }
        return $objects[$id];
    }

    /**
     * Rebuild one branch of the matcher tree (see encodeNode()) and check that each route belongs to the
     * tree's domain, in one pass.
     *
     * @param array<int,Route> $routes
     * @param array<int,?string> $routeDomains domain of each route, by route ID
     * @return array<string,RouteNode>
     */
    private function decodeBranch(mixed $node, array $routes, array $routeDomains, ?string $domain): array {
        if ( ! is_array($node) || ($node[0] ?? null) !== 'a' || ! is_array($node[1] ?? null)) {
            throw new UnexpectedValueException('A compiled matcher branch is invalid.');
        }
        $decoded = [];
        foreach ($node[1] as $key => $child) {
            if (is_int($child)) {
                if ( ! isset($routes[$child])) {
                    throw new UnexpectedValueException('A compiled matcher route ID is invalid.');
                }
                if ($routeDomains[$child] !== $domain) {
                    throw new UnexpectedValueException('A compiled route belongs to a different domain tree.');
                }
                $decoded[$key] = $routes[$child];
                continue;
            }
            if (is_array($child) && ($child[0] ?? null) === 'p') {
                $decoded[$key] = new RouteParameter(
                    $this->decodeString($child[1] ?? null),
                    $this->decodeBranch($child[4] ?? null, $routes, $routeDomains, $domain),
                    optional: (bool) ($child[2] ?? false),
                    default: isset($child[3]) ? $this->decodeString($child[3]) : null,
                );
                continue;
            }
            $decoded[$key] = $this->decodeBranch($child, $routes, $routeDomains, $domain);
        }
        /** @phpstan-ignore return.type (RouteNode is the routing API's finite approximation of recursive subtrees) */
        return $decoded;
    }

    /**
     * @return list<object>
     */
    private function unserializeObjectPool(mixed $payload): array {
        if ( ! is_string($payload)) {
            throw new UnexpectedValueException('The compiled route object pool is missing.');
        }
        $objects = $this->failOnErrors(static fn (): mixed => unserialize($payload, ['allowed_classes' => true]));
        if ( ! is_array($objects) || ! array_is_list($objects)) {
            throw new UnexpectedValueException('The compiled route object pool is invalid.');
        }
        foreach ($objects as $object) {
            if ( ! is_object($object)) {
                throw new UnexpectedValueException('The compiled route object pool contains a non-object value.');
            }
        }
        /** @var list<object> $objects Validated element by element above. */
        return $objects;
    }

    /**
     * @return array<string,int|null>
     */
    private function createSourceManifest(): array {
        $files = [];
        foreach ($this->routeSources as $source) {
            if (is_dir($source)) {
                $matches = glob(rtrim($source, '/\\') . DIRECTORY_SEPARATOR . '*.php') ?: [];
                array_push($files, ...$matches);
            } else {
                $files[] = $source;
            }
        }
        foreach ($this->controllerSources as $source) {
            if ( ! is_dir($source)) {
                $files[] = $source;
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source));
            $matches = new RegexIterator($iterator, '/^.+\.php$/i', RegexIterator::GET_MATCH);
            /** @var array{0:string} $match */
            foreach ($matches as $match) {
                $files[] = $match[0];
            }
        }

        $manifest = [];
        foreach (array_unique($files) as $file) {
            $path = realpath($file) ?: $file;
            $mtime = @filemtime($path);
            $manifest[$path] = $mtime === false ? null : $mtime;
        }
        ksort($manifest);
        return $manifest;
    }

    private function writeAtomically(string $contents): void {
        $directory = dirname($this->file);
        $this->ensureDirectory($directory);

        $lockFile = $this->file . '.lock';
        $lock = fopen($lockFile, 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RouteCacheCompilationException(sprintf('Unable to lock route cache "%s".', $this->file));
        }

        $temporaryFile = $this->temporaryFileName();
        try {
            $bytes = file_put_contents($temporaryFile, $contents);
            if ($bytes !== strlen($contents)) {
                throw new RouteCacheCompilationException(sprintf('Unable to write complete route cache "%s".', $temporaryFile));
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($temporaryFile, true);
            }
            $probe = require $temporaryFile;
            if ( ! is_array($probe) || ($probe['version'] ?? null) !== self::FORMAT_VERSION) {
                throw new RouteCacheCompilationException('Generated route cache failed its format validation.');
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($this->file, true);
            }
            if ( ! rename($temporaryFile, $this->file)) {
                throw new RouteCacheCompilationException(sprintf('Unable to publish route cache "%s".', $this->file));
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($this->file, true);
            }
        } finally {
            if (is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Create the cache directory, tolerating another worker creating it concurrently.
     *
     * `mkdir()` raises a warning when the directory appears between the `is_dir()` check and the call. `@` would not
     * stop an application error handler that ignores the silence operator (and logs it), so the warning is captured by
     * a handler of its own and the outcome is verified instead.
     */
    private function ensureDirectory(string $directory): void {
        if (is_dir($directory)) {
            return;
        }
        $reason = null;
        set_error_handler(static function (int $severity, string $message) use (&$reason): bool {
            $reason = $message;
            return true;
        }, E_WARNING);
        try {
            $created = mkdir($directory, 0775, true);
        } finally {
            restore_error_handler();
        }
        if ($created || is_dir($directory)) {
            return;
        }
        throw new RouteCacheCompilationException(
            sprintf('Unable to create route cache directory "%s"%s.', $directory, $reason === null ? '' : ': ' . $reason),
        );
    }

    /**
     * A per-writer temporary name in the cache directory, so `rename()` stays on one filesystem and writers never
     * share a half-written file.
     */
    private function temporaryFileName(): string {
        return $this->file . '.' . bin2hex(random_bytes(6)) . self::TEMPORARY_SUFFIX;
    }
}
