<p align="center">
  <img src="https://raw.githubusercontent.com/kalimulhaq/rememberry/main/.github/assets/banner.png" alt="Rememberry: a call is remembered through a fresh and a stale window under a versioned key" width="100%" />
</p>

# Rememberry

[![Latest Version on Packagist](https://img.shields.io/packagist/v/kalimulhaq/rememberry.svg?style=flat-square)](https://packagist.org/packages/kalimulhaq/rememberry)
[![Total Downloads](https://img.shields.io/packagist/dt/kalimulhaq/rememberry.svg?style=flat-square)](https://packagist.org/packages/kalimulhaq/rememberry)
[![GitHub Stars](https://img.shields.io/github/stars/kalimulhaq/rememberry?style=flat-square)](https://github.com/kalimulhaq/rememberry/stargazers)
[![Tests](https://github.com/kalimulhaq/rememberry/actions/workflows/main.yml/badge.svg?branch=main)](https://github.com/kalimulhaq/rememberry/actions/workflows/main.yml)
[![PHPStan](https://github.com/kalimulhaq/rememberry/actions/workflows/phpstan.yml/badge.svg?branch=main)](https://github.com/kalimulhaq/rememberry/actions/workflows/phpstan.yml)
[![Code Style](https://github.com/kalimulhaq/rememberry/actions/workflows/pint.yml/badge.svg?branch=main)](https://github.com/kalimulhaq/rememberry/actions/workflows/pint.yml)
[![PHP](https://img.shields.io/packagist/php-v/kalimulhaq/rememberry.svg?style=flat-square&logo=php&logoColor=white)](https://packagist.org/packages/kalimulhaq/rememberry)
[![Laravel](https://img.shields.io/badge/Laravel-11%2B-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![License](https://img.shields.io/github/license/kalimulhaq/rememberry?style=flat-square)](LICENSE.md)

Rememberry remembers the result of an expensive call, so any method, query or endpoint can use it: no cache keys to build by hand, no cache tags, no stampede on a cold cache. It is built on Laravel's `Cache::flexible` and works on every cache store, including `file` and `database`.

```php
$stats = Rememberry::remember('stats.customers', ['status' => 'active'], fn () => $this->expensiveStats());
```

### What it does

| Feature | What it does |
|---------|--------------|
| Fresh and stale windows | A value is served as is while it is fresh. After that the old value is still served while one refresh runs after the response, so a caller never waits on a slow call once a value exists |
| One computation on a cold key | When there is no value yet, one caller computes it and the others wait. A waiter that waits too long computes the value itself |
| Safe keys | The key holds the namespace, a version, the user and a hash of the normalized inputs, so a result is never served to a caller whose inputs or user differ |
| Invalidation without tags | `bump()` starts new entries for one namespace. The old entries expire by their own windows |
| Kill switch | One config value turns the cache off. Every call then runs its callback |

### What it supports

- **PHP** 8.3 or newer, and **Laravel** 11.24 or newer (11, 12 and 13).
- **Cache stores**: array, file, database, memcached, redis and any other store. Atomic locks are used when the store supports them.
- **Callers** you control: a per-call window, a per-namespace window, a shared result or one per user, and your own key scope (for example the company).

---

## Installation

```bash
composer require kalimulhaq/rememberry
```

The service provider and facade are auto-discovered by Laravel.

### Publish Config

```bash
php artisan vendor:publish --provider="Kalimulhaq\Rememberry\RememberryServiceProvider" --tag="config"
```

---

## Configuration

`config/rememberry.php`

```php
return [

    // When false: every call runs its callback and nothing is stored.
    'enabled' => env('REMEMBERRY_ENABLED', true),

    // The cache store name from config/cache.php. null uses the default store.
    'store' => env('REMEMBERRY_STORE'),

    // The first segment of every key and lock name this package writes.
    'prefix' => 'rememberry',

    /*
    |--------------------------------------------------------------------------
    | Default Windows (seconds)
    |--------------------------------------------------------------------------
    | fresh: a value is served as is.
    | stale: after that the old value is still served while one refresh runs.
    | After both windows the value is gone and the next call computes it again.
    */
    'fresh' => 60,
    'stale' => 60,

    /*
    |--------------------------------------------------------------------------
    | Single Computation Lock (seconds)
    |--------------------------------------------------------------------------
    | hold: the lock frees itself after this time if its request dies.
    | wait: a waiting call computes the value itself after this time.
    */
    'lock' => [
        'hold' => 60,
        'wait' => 15,
    ],

    // When true, a null result is remembered too (stored in a small wrapper).
    'cache_null' => false,

    // The class that adds the "who is asking" part to every key.
    'scope' => Kalimulhaq\Rememberry\Support\AuthKeyScope::class,

    // Optional per-namespace windows, keyed by the exact namespace string.
    'namespaces' => [
        // 'stats.customers' => ['fresh' => 60, 'stale' => 60],
    ],

];
```

> **`enabled`** (default `true`): set `REMEMBERRY_ENABLED=false` to switch the cache off without a code change. Every `remember()` call then runs its callback and nothing is stored.

> **`store`** (default `null`): use a dedicated store when you want the cache on its own server or database. The store must keep values for the whole stale window.

> **`cache_null`** (default `false`): a cache store treats `null` as "nothing cached", so by default a callback that returns `null` runs on every call. Set it to `true` to remember `null` as well. A single call can override the config with its `cacheNull` argument. The mode is part of the key, so changing it starts new entries and never reads the old ones.

> **`scope`**: the default adds the default guard and the id of its authenticated user. See [Who Is Asking](#who-is-asking) to add more, such as the company.

> **`namespaces`**: the keys are flat strings, so `stats` and `stats.customers` are two separate entries and never clash.

---

## Quick Start

### Remember a Result

```php
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;

$rows = Rememberry::remember(
    'stats.customers',                 // the call site
    ['status' => 'active'],            // every input that changes the result
    fn () => Customer::stats('active'), // computed only when nothing is cached
);
```

### Share One Result With Every User

By default each user has their own entry. Pass `shared: true` only when the result cannot depend on who is asking.

```php
$countries = Rememberry::remember('lookups.countries', [], fn () => Country::all()->toArray(), shared: true);
```

### Set the Windows for One Call

```php
$rows = Rememberry::remember('reports.sales', [$month], $callback, fresh: 300, stale: 600);
```

A call uses its own `fresh` and `stale` first, then the entry for its namespace in the config, then the defaults.

### Start New Entries

```php
Rememberry::bump('stats.customers');
```

`bump()` makes every old entry of that namespace unreachable. Nothing is deleted: the old entries expire by their own windows. Rememberry never uses cache tags.

---

## Detailed Example

A repository method that runs a slow grouped query, and clears it when the data changes.

```php
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;

class CustomerRepository
{
    public function stats(array $filters): array
    {
        return Rememberry::remember('stats.customers', $filters, function () use ($filters) {
            return Customer::query()
                ->when($filters['region'] ?? null, fn ($query, $region) => $query->where('region', $region))
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->get()
                ->toArray(); // plain arrays, not models
        });
    }

    public function import(array $rows): void
    {
        // ... write the customers ...

        Rememberry::bump('stats.customers');
    }
}
```

With the default windows:

- First call: runs the query and stores the result.
- Calls within 60 seconds: served from the cache, no query.
- Calls from 60 to 120 seconds: the old result is served, and one refresh runs after the response.
- After 120 seconds: the value is gone and the next call runs the query again.
- After `import()`: the next call runs the query, whatever the age of the old entry.

---

## API Reference

### Methods

| Method | Returns | Description |
|--------|---------|-------------|
| `Rememberry::remember($namespace, $parts, $callback, $shared, $fresh, $stale, $cacheNull)` | `mixed` | The cached result of the callback, computed when it is missing or past its windows |
| `Rememberry::bump($namespace)` | `void` | Start new entries for one namespace |
| `Rememberry::enabled()` | `bool` | Whether the cache is on |

### `remember()` Arguments

| Argument | Type | Description |
|----------|------|-------------|
| `$namespace` | `string` | Dotted name of the call site, for example `stats.customers` |
| `$parts` | `array` | Every input that changes the result |
| `$callback` | `Closure` | Computes the result when it is not cached |
| `$shared` | `bool` | `true` only when the result is the same for every caller. Default `false` |
| `$fresh` | `?int` | Seconds the value is served as is. `null` uses the namespace or default window |
| `$stale` | `?int` | Seconds the old value is served while it refreshes. `null` uses the namespace or default window |
| `$cacheNull` | `?bool` | `true` to remember a `null` result. `null` uses the `cache_null` config |

### Key Parts

Put every input that changes the result in `$parts`: filters, ids, dates, flags. Two calls with the same parts get the same entry. Two calls with different parts never share one.

- **Allowed:** scalars, `null`, arrays, enums, `Arrayable`, `DateTimeInterface` and `Stringable`.
- **Order:** an associative array is sorted by key, so `['a' => 1, 'b' => 2]` and `['b' => 2, 'a' => 1]` give the same key. A list keeps its order.
- **Anything else** (any other object) throws an `InvalidArgumentException`.

### Who Is Asking

Every key holds a scope. The default scope adds the name of the default guard and the id of its authenticated user, so two guards with the same id (for example `web` and `portal`) never share an entry. A guest gets one shared guest entry on every guard. A `shared: true` call adds nothing.

To add more, such as the company, write a class that implements `Kalimulhaq\Rememberry\Contracts\KeyScope` and set it as `scope` in the config. `parts()` receives the `shared` flag and returns short strings:

```php
use Kalimulhaq\Rememberry\Contracts\KeyScope;

class CompanyKeyScope implements KeyScope
{
    public function parts(bool $shared): array
    {
        $user = auth()->user();

        return $shared ? ['c'.$user?->company_id] : ['c'.$user?->company_id, 'u'.$user?->id];
    }
}
```

---

## How It Works

- **Key:** `{prefix}:{namespace}:v{version}:{scope parts}:{hash of the normalized parts}`.
- **Version:** one token per namespace. `bump()` writes a new random token. A missing token is created, never read as a fixed default, so a store that drops the token starts a new generation and old entries do not come back.
- **Warm key:** the value is read through `Cache::flexible`.
- **Cold key:** the read and the store run under one lock, so a waiter finds the stored value and the callback runs once. A waiter that times out computes the value itself.
- **Stale value:** `Cache::flexible` serves it and refreshes it after the response in an HTTP request. In a console command or a queue job the refresh runs at once.

### Limits

- **Store what is plain.** Return arrays and scalars from the callback, not Eloquent models, if the value is cached across deploys.
- **Old entries stay until they expire.** A bump does not delete them. Every entry has a finite window, so they expire by themselves.
- **A custom store that does not implement atomic locks** cannot run the cold-key lock. A cold key can then be computed by more than one caller. Every store that ships with Laravel supports locks.
- **The stale refresh uses `defer`.** It runs after the response, so a refresh that fails does not reach the caller.

---

## Testing

```bash
composer test
```

```bash
composer test-coverage   # generates HTML coverage report in /coverage
```

## Code Quality

```bash
composer analyse   # PHPStan (Larastan) static analysis
composer format    # apply Laravel Pint code style
composer lint      # check code style without modifying files
```

---

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for recent changes.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security

If you discover a security issue please email [kalim.dir@gmail.com](mailto:kalim.dir@gmail.com) rather than using the public issue tracker.

## Credits

- [Kalim ul Haq](https://github.com/kalimulhaq)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

## Support

If you find this package useful, consider supporting me on Ko-fi!

[![Support me on Ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/kalimulhaq)
