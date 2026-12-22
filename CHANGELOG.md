# Changelog

## 0.6.2

### Fixed

- The compiled route cache no longer logs `mkdir(): File exists` when several workers (for example RoadRunner workers) compile it into a directory that does not exist yet. Losing the `mkdir()` race is now harmless: the directory is re-checked and the warning is not raised.
- The cache file and the `<file>.failed` marker are written to a unique temporary file next to the target and moved into place with `rename()`, so concurrent writers never share a temporary file and readers never see a partial file. `clear()` also removes leftover temporary files.

## 0.6.1

### Fixed

- PHP 8.6: the compiled route cache no longer fails when a route dependency calls an API that PHP deprecates. Deprecations raised while (un)serializing route dependencies are passed to the application's error handler (or PHP's own) instead of aborting the compilation. On PHP 8.6 this made every route with a closure handler fall back to live routes, because `laravel/serializable-closure` below 2.1 calls the deprecated `spl_object_hash()`.

### Changed

- Requires `laravel/serializable-closure ^2.1`, the first release that supports PHP 8.6.

## 0.6.0

Applications on `^0.5` do not receive this release; widen the constraint to `^0.6` to adopt it.

### Added

- Lazy compiled routes: routes restored from the compiled cache are PHP 8.4 lazy ghosts and are rebuilt on first use. Cached `setup()` is about 40 % faster (300 routes: 0.32 → 0.19 ms; 1000 routes: 1.10 → 0.63 ms). New option `cache.lazyRoutes` (default `true`) and `CompiledRouteCache` constructor argument `lazyRoutes`.
- Route modules: new option `routeModules` (and `Router` constructor argument `routeModules`) maps a URL prefix to route files that are included only for requests under that prefix, for name lookups that miss, and for full route listings. Without the compiled cache, a request under one of 8 modules holding 80 % of 1000 routes takes 0.30 ms instead of 1.01 ms. See README, "Route modules".

### Changed

- Compiled routes are uninitialized until used. `var_dump()`, `print_r()` and debuggers show an uninitialized lazy object until the route state is read; `serialize()`, `clone` and `==` initialize the route first. Identity (`===`, `spl_object_id()`) is unchanged.
- Middleware and parameter-validator services of a lazy route are resolved from the container on the route's first use, not during `setup()`. A missing service now fails the request that uses the route instead of making the cache fall back to live routes. Routes with parameter validators are still initialized during `setup()`. Set `cache.lazyRoutes: false` for the 0.5 behaviour.
- The routing Tracy panel of `lsr/core` reads `Router::$availableRoutes` and initializes every route it lists; with route modules it lists only the modules loaded by the request.
- `Router::restoreCompiledRoutes()` (internal) takes an `attachRoutes` argument; `Route::restoreCompiledPath()` is new and internal.
