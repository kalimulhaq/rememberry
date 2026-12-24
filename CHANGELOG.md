# Changelog

All notable changes to `rememberry` will be documented in this file.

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
