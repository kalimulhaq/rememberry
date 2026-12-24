# Changelog

All notable changes to `rememberry` will be documented in this file.

## [1.1.0] — 2026-12-24

### Added
- A route response cache. The `rememberry.cache` middleware remembers the whole response of a `GET` or `HEAD` route, with `rememberry.cache:300,reports,shared` to set the fresh seconds, the namespace and one shared entry. `CacheResponse::using()` builds the same string (#1).
- `rememberry.nocache` keeps one route of a cached group out of the cache. It works before or after `rememberry.cache`.
- The key of a response holds the method, host, path, the normalized query, whether the request asks for JSON, the values of the headers in `responses.vary`, and the user.
- A `ResponseProfile` contract with a `DefaultResponseProfile` that refuses what is unsafe to share: any request that is not a real `GET` or `HEAD`, a request with a body, an `Authorization` header with no user, a non-2xx response, a cookie, a streamed or file response, `no-store` or an explicit `private`, a body that holds the session CSRF token, and a body over `responses.max_bytes`.
- `php artisan rememberry:clear {namespace?}` starts new entries for a namespace.
- A `responses` block in `config/rememberry.php`: `profile`, `namespace`, `fresh`, `headers`, `vary`, `max_bytes` and `hit_header`.
- A hit keeps the content, caching and security headers of the live response by default (`Cache-Control`, `Content-Disposition`, `Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy` and more), so a cached page is protected like the first one.

### Changed
- `composer.json` requires `illuminate/console`, `illuminate/http` and `illuminate/routing`. A Laravel app already has them.

## [1.0.0] — 2026-12-24

### Added
- `Rememberry::remember()`: remembers the result of a callback through `Cache::flexible`, with a fresh window and a stale window. Windows come from the call, the namespace entry in the config, or the defaults.
- A cold-key lock around the whole read and store, so one caller computes a missing value and the others wait. A waiter that times out computes the value itself.
- A key built from the namespace, a version token, the scope and a hash of the normalized inputs. Associative inputs are sorted, so their order does not change the key.
- `Rememberry::bump()`: starts new entries for one namespace without cache tags. It writes a new random token, so it works on every cache store, including the database store.
- A `KeyScope` contract and a default `AuthKeyScope` that adds the default guard and the id of its authenticated user, so equal ids on two guards never share an entry. A call can set `shared: true`.
- Null results are never cached by default. `cache_null` in the config or the `cacheNull` argument turns it on.
- A kill switch (`REMEMBERRY_ENABLED`), an optional cache store name, a key prefix, and a flat per-namespace window map in `config/rememberry.php`.
- The `Rememberry` facade, and PHP 8.3+ with Laravel 11.24, 12 and 13 support.
