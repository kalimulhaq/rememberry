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
| Route response cache | A route middleware remembers a whole response, so the controller does not run again for the same request. See [Cache a Route](#cache-a-route) |
| Model query cache | A trait on an Eloquent model remembers its read queries, and a write to a table starts new entries for every query that reads it. See [Cache a Model Query](#cache-a-model-query) |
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

    /*
    |--------------------------------------------------------------------------
    | Route Response Cache
    |--------------------------------------------------------------------------
    | Used by the `rememberry.cache` route middleware.
    */
    'responses' => [
        // Decides which requests and responses are cached.
        'profile' => Kalimulhaq\Rememberry\Support\DefaultResponseProfile::class,

        // The namespace of the entries. `php artisan rememberry:clear` starts new ones.
        'namespace' => 'responses',

        // Seconds a response is served as is. null uses the default `fresh` above.
        'fresh' => null,

        // The response headers that are kept on a hit. Others are dropped.
        // A list you set replaces this one, so keep the security headers your routes rely on.
        'headers' => [
            'content-type', 'content-language', 'etag', 'last-modified', 'cache-control',
            'content-disposition', 'content-security-policy', 'content-security-policy-report-only',
            'x-content-type-options', 'x-frame-options', 'referrer-policy', 'permissions-policy',
        ],

        // Request headers that make a different entry, for example 'Accept-Language'.
        'vary' => [],

        // A larger body is returned but not stored. 0 turns the limit off.
        'max_bytes' => 1048576,

        // A response header that says `hit` or `miss`. null adds nothing.
        'hit_header' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Query Cache
    |--------------------------------------------------------------------------
    | Used by models that use the `Rememberable` or `RememberableByDemand` trait.
    */
    'queries' => [
        // Seconds a query result is served. A query can set its own: ->cached(300).
        // An entry for the `queries` namespace in `namespaces` above overrides it.
        'fresh' => 60,

        // A query that returns more rows is run, but its rows are not stored (a small marker is). 0 turns the limit off.
        'max_rows' => 1000,

        // Table names (as written in a query, without the table prefix) that are never cached.
        'exclude' => [],

        // When true, every write made through Laravel starts new entries for the tables it changed.
        'watch_writes' => true,
    ],

];
```

> **`enabled`** (default `true`): set `REMEMBERRY_ENABLED=false` to switch the cache off without a code change. Every `remember()` call then runs its callback and nothing is stored.

> **`store`** (default `null`): use a dedicated store when you want the cache on its own server or database. The store must keep values for the whole stale window.

> **`cache_null`** (default `false`): a cache store treats `null` as "nothing cached", so by default a callback that returns `null` runs on every call. Set it to `true` to remember `null` as well. A single call can override the config with its `cacheNull` argument. The mode is part of the key, so changing it starts new entries and never reads the old ones.

> **`scope`**: the default adds the default guard and the id of its authenticated user. See [Who Is Asking](#who-is-asking) to add more, such as the company.

> **`namespaces`**: the keys are flat strings, so `stats` and `stats.customers` are two separate entries and never clash.

> **`responses`**: the settings of the route middleware. The block is new in 1.1.0 and every default keeps the callback cache as it was, so existing apps change nothing. See [Cache a Route](#cache-a-route) for what each key does.

> **`queries`**: the settings of the model query cache. The block is new in 1.2.0. Nothing is cached until a model uses one of the traits, so existing apps change nothing. See [Cache a Model Query](#cache-a-model-query) for what each key does.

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

## Cache a Route

The `rememberry.cache` route middleware remembers the whole response of a route, so the controller does not run again for the same request. It is built on the same engine as `remember()`: a cold route is computed once while other requests wait, `rememberry:clear` starts new entries, and the kill switch turns it off.

```php
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'rememberry.cache:300,reports'])->group(function () {
    Route::get('/reports/sales', [ReportController::class, 'sales']);
    Route::get('/reports/customers', [ReportController::class, 'customers']);
});
```

List `rememberry.cache` after the middleware that signs the user in (`auth` above), because the user part of the key is read when it starts.

### Choose the Window, Namespace and Sharing

| Middleware | Meaning |
|------------|---------|
| `rememberry.cache` | The default window and the `responses` namespace |
| `rememberry.cache:300` | Fresh for 300 seconds |
| `rememberry.cache:300,reports` | Fresh for 300 seconds, in the `reports` namespace |
| `rememberry.cache:300,reports,shared` | The same, and one entry for every user |
| `rememberry.cache:,reports` | The default window, in the `reports` namespace |
| `rememberry.cache:,,shared` | The default window and namespace, one entry for every user |

`CacheResponse::using()` builds the same string, so a typo is caught by your editor:

```php
use Kalimulhaq\Rememberry\Http\Middleware\CacheResponse;

Route::get('/reports/sales', [ReportController::class, 'sales'])
    ->middleware(CacheResponse::using(fresh: 300, namespace: 'reports', shared: true));
```

On a controller that uses `HasMiddleware` (`Illuminate\Routing\Controllers\HasMiddleware` and `Middleware`):

```php
public static function middleware(): array
{
    return [new Middleware('rememberry.cache:300,reports', only: ['sales'])];
}
```

A fresh window that is not a number, or a third parameter other than `shared`, throws an `InvalidArgumentException`.

- **Window:** the route's seconds first, then `responses.fresh`, then the namespace entry or the default `fresh`. A route has no stale window: after the fresh seconds the next request runs the controller again.
- **Per user:** like `remember()`, each user has their own entry unless the route says `shared`. A guest has one shared guest entry.

### What Makes a Different Entry

- The method (`GET` and `HEAD` are separate), the host, the path and the query string. The order of the query does not matter: `?a=1&b=2` and `?b=2&a=1` are one entry.
- Whether the request expects JSON (Laravel's `expectsJson()`, for example an `Accept: application/json` header). A JSON and an HTML request for the same URL are two entries.
- The values of the headers in `responses.vary`. For example, with `'vary' => ['Accept-Language']` each language has its own entry.
- The user, as described above.

### What Is Cached

A request is cached only when it is:

- a real `GET` or `HEAD` request. A `POST` is never cached, even with `_method=GET`,
- without a body,
- without an `Authorization` header while the default guard has no user. The caller is someone the key cannot tell apart.

A response is stored only when:

- its status is 2xx,
- it sets no cookie,
- it has a body (a streamed or file response does not),
- the app did not mark it `Cache-Control: no-store` or `private`. The `no-cache, private` that Laravel adds when you set nothing does not count,
- its body does not hold the CSRF token of the visitor's session, so a page with `@csrf` is never shared,
- its body is not larger than `responses.max_bytes`.

Everything else runs the controller as usual and reaches the client unchanged. A hit is rebuilt from the stored status, body and the headers in `responses.headers`. Other headers, such as `X-Request-Id`, are not sent on a hit. The default list keeps the content, caching and security headers (`Content-Security-Policy`, `X-Frame-Options`, `Content-Disposition` and similar), so a hit is protected like the live response. If you set your own `responses.headers`, it replaces the list: keep the security headers your routes rely on. A per-request CSP nonce is stored with its page, so every visitor would get the same nonce: put `rememberry.nocache` on a route that uses one.

To change these rules, write a class that implements `Kalimulhaq\Rememberry\Contracts\ResponseProfile` and set it as `responses.profile`:

```php
use Illuminate\Http\Request;
use Kalimulhaq\Rememberry\Contracts\ResponseProfile;
use Symfony\Component\HttpFoundation\Response;

class PublicPagesProfile implements ResponseProfile
{
    public function shouldCache(Request $request): bool
    {
        return $request->isMethod('GET') && ! $request->hasCookie('preview');
    }

    public function shouldStore(Request $request, Response $response): bool
    {
        return $response->getStatusCode() === 200;
    }
}
```

A profile replaces the default rules, so it must keep the ones you still want. Caching a `POST` also needs a key that holds the body, which the middleware does not add.

### Keep a Route Out of the Cache

Put `rememberry.nocache` on a route of a cached group. It works listed before or after `rememberry.cache`.

```php
Route::middleware('rememberry.cache:300')->group(function () {
    Route::get('/prices', PriceController::class);
    Route::get('/prices/live', LivePriceController::class)->middleware('rememberry.nocache');
});
```

Do not use `withoutMiddleware('rememberry.cache')` for this. Laravel removes a middleware only when the whole string matches, so it does not remove `rememberry.cache:300`. It works only with the exact string, for example `withoutMiddleware(CacheResponse::using(fresh: 300))`.

### Clear the Cache

```bash
php artisan rememberry:clear            # the namespace in responses.namespace
php artisan rememberry:clear reports    # one namespace
```

The same from code: `Rememberry::bump('responses')`. Nothing is deleted: the old entries expire by their own windows.

### Debug a Hit

Set `responses.hit_header` to a header name, for example `X-Rememberry`. Each response then carries `hit` or `miss`.

### Notes

- **A route that is never stored queues same-key requests.** A cold key is computed under a lock, and a response that is not stored leaves the key cold, so the next request for it waits for the one before it (up to `lock.wait` seconds). Put `rememberry.nocache` on a route that can never be cached, such as one that always sets a cookie.
- **Entries follow the URL.** Every distinct host, path and query string is an entry of up to `responses.max_bytes`. Set Laravel's `TrustHosts` middleware so a made-up `Host` header cannot create entries, keep `max_bytes` modest, and use a short window on routes with many query strings.
- **Switches.** `REMEMBERRY_ENABLED=false` makes `rememberry.cache` pass every request through. `cache_null` has no effect on routes: a response that is not stored is never remembered as `null`.
- **In your tests**, `getJson()` sends a request body, so the default profile does not cache it. Use `$this->get('/reports', ['Accept' => 'application/json'])`.

---

## Cache a Model Query

Add a trait to an Eloquent model and its read queries are remembered. A write to a table starts new entries for every query that reads it, so the next read goes to the database again. It is built on the same engine as `remember()`: a cold query is computed once while other requests wait, `rememberry:clear` starts new entries, and the kill switch turns it off.

Choose the trait for each model:

| Trait | Behavior |
|-------|----------|
| `RememberableByDemand` | A query is cached only when you write `->cached()` |
| `Rememberable` | Every read is cached. Write `->withoutCache()` to skip one |

```php
use Illuminate\Database\Eloquent\Model;
use Kalimulhaq\Rememberry\Concerns\RememberableByDemand;

class Post extends Model
{
    use RememberableByDemand;
}

Post::query()->where('published', true)->cached()->get();   // remembered for queries.fresh seconds
Post::query()->cached(300)->count();                        // fresh for 300 seconds
Post::query()->cached(shared: false)->get();                // one entry per user
Post::query()->get();                                       // not cached
```

```php
use Kalimulhaq\Rememberry\Concerns\Rememberable;

class Tag extends Model
{
    use Rememberable;
}

Tag::query()->get();                  // remembered
Tag::query()->withoutCache()->get();  // read from the database
```

Use one trait on a model, never both: PHP stops with a trait collision when the class loads.

### What Is Cached

`get()`, `first()`, `find()`, `count()`, `sum()` and the other aggregates, `pluck()`, `paginate()` (the page and the count are two entries) and `exists()`. An empty result, `0` and `false` are remembered too. `chunk()`, `each()` and `lazy()` read their pages through `get()`, so each page is cached on its own: use `withoutCache()` in a batch job. `cursor()` streams rows and is never cached.

A result is stored as plain rows, and every hit builds new models from them. An eager load is a query of its own, so it is cached only when the related model asks for it: `Author::query()->cached()->with(['posts' => fn ($query) => $query->cached()])->get()`.

### How a Write Starts New Entries

Rememberry listens to every SQL statement Laravel runs. When one writes to a table, every cached query that reads that table is dropped. It sees model saves and deletes, `DB::table()` writes, raw statements, `upsert`, `insertUsing`, `truncate`, schema changes and a text with several statements.

- Inside a transaction the new entries start **after the commit**, once per table. A rollback changes nothing. Outside a transaction they start at once.
- A query is tied to **every table it reads**: the `from` table, joins, `joinSub`, `selectSub`, `whereIn` with a query, `whereExists`, `whereHas`, `withCount`, `orderBy` with a query and unions. A write to any of them drops the entry.
- Many writes to one table in a transaction start new entries once.
- A write to another table leaves the entry alone.

### Who Gets the Entry

A result is **shared by default**: every user is served the same entry, because the SQL and its bindings already hold what makes the rows differ. Use `->cached(shared: false)` for a query whose result depends on the user in a way the SQL does not show.

The key also holds the connection name, the database, the host, the schema or `search_path`, and the primary of a read/write split, so two tenants on one connection name never share an entry.

### How Long It Is Served

A query result has a fresh time and no stale window. The first match wins:

1. `->cached(300)` on the query,
2. an entry for the `queries` namespace in `namespaces`, for example `'queries' => ['fresh' => 120]`,
3. `queries.fresh` (default 60).

### What Always Runs on the Database

These queries run live and are never served from the cache. Most store nothing.

- A query **inside an open transaction**, so it sees its own uncommitted writes.
- A query with a **lock** (`lockForUpdate()`, `sharedLock()`), with `useWritePdo()`, or run in **pretend** mode.
- A query that reads a table Rememberry cannot see: a **raw `select`** the builder did not make (`whereRaw('id in (select ...)')`, `selectRaw` with a sub-select), a **raw `from` or join table** (`fromRaw`, `DB::raw('table')`), and a **count condition** on a relation such as `has('posts', '>', 1)`. `whereHas('posts')` is cached.
- A query that **orders at random** (`inRandomOrder()`).
- A query with a **binary or non-UTF-8 binding or value**, or a **date object binding** such as a `Carbon` (a date written as text is fine).
- A result of **more than `queries.max_rows` rows**. A small marker is stored instead, so the next calls do not queue on the lock.
- A table listed in **`queries.exclude`**, also when it is only joined.

A read that fills the cache always reads the **primary** of a read/write split, so a lagging replica cannot store old rows under a new version.

### Start New Entries Yourself

```php
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;

Rememberry::bumpTable('posts');            // the default connection
Rememberry::bumpTable('posts', 'reports'); // another connection
Rememberry::version('queries');            // the current version token of a namespace
```

```bash
php artisan rememberry:clear queries    # every cached query at once
```

`bumpTable()` takes the table name as written in a query, without the table prefix. Use it after a change Rememberry cannot see.

### Notes

- **Changes outside Laravel are not seen.** A write made by another application, a trigger, `ON DELETE CASCADE`, a stored procedure, a write through a database view, and a data-modifying CTE in PostgreSQL (`with x as (delete ...)`) do not start new entries. The fresh time is how long such a change can stay hidden. Call `bumpTable()` when you know about one.
- **Only the SQL is in the key.** A result that depends on a session variable, a row-level security policy or a time function inside raw SQL (`now()`) is cached for the fresh time. Put the value in a binding, or run that query with `withoutCache()`.
- **Two models on one table share an entry** when their SQL and bindings are identical.
- **Tests.** `RefreshDatabase` and `DatabaseTransactions` run every test inside a transaction, so queries run live there. Test caching with a test that does not use a transaction.
- **Write-heavy tables.** Each write to a cached table costs one cache write after the commit. Put such a table in `queries.exclude`.
- **The kill switch.** `REMEMBERRY_ENABLED=false` runs every query live. Writes made while it is off are not seen, so an entry stored before it can be served again for its fresh time after you switch it on.
- **A failing bump is reported, not thrown.** If the cache store is down when a write finishes, the write succeeds and the error goes to your exception handler. An entry stored before the failure can be served until its fresh time ends.
- **`watch_writes` set to `false`** stops the listener. Then only the fresh time and `bumpTable()` start new entries.
- **Packages that replace the base query builder** of a model cannot be combined with these traits.
- **Tested on SQLite.** The suite runs the model query cache on SQLite with the array, file and database cache stores. The SQL reading is tested on MySQL, PostgreSQL, SQLite and SQL Server statements as text, but it has not been run against a MySQL or PostgreSQL server.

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
| `Rememberry::version($namespace)` | `string` | The current version token of a namespace |
| `Rememberry::bumpTable($table, $connection)` | `void` | Start new entries for the cached model queries that read one table. `$connection` is optional |

### Route Cache

| Name | Kind | Description |
|------|------|-------------|
| `rememberry.cache[:fresh,namespace,shared]` | Route middleware | Remembers the response of a route. See [Cache a Route](#cache-a-route) |
| `rememberry.nocache` | Route middleware | Keeps one route out of the cache |
| `CacheResponse::using($fresh, $namespace, $shared)` | `string` | Builds the `rememberry.cache` middleware string |
| `Contracts\ResponseProfile` | Contract | `shouldCache($request)` and `shouldStore($request, $response)`. Set your class as `responses.profile` |
| `rememberry:clear {namespace?}` | Artisan command | Starts new entries for a namespace. Default: `responses.namespace` |

### Model Query Cache

| Name | Kind | Description |
|------|------|-------------|
| `Concerns\RememberableByDemand` | Model trait | A query is cached only when it calls `cached()` |
| `Concerns\Rememberable` | Model trait | Every read is cached unless it calls `withoutCache()` |
| `->cached($fresh = null, $shared = true)` | Query builder | Remember this query. `$fresh` is the seconds, `$shared` is `false` for one entry per user |
| `->withoutCache()` | Query builder | Run this query on the database |
| `rememberry:clear queries` | Artisan command | Starts new entries for every cached query |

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
- **Route cache:** the middleware is the callback of `remember()`. It stores a plain array of the status, the kept headers and the body, never a response object.
- **Model query cache:** a model trait gives the model a query builder that asks the cache before `runSelect()` and `exists()`. The key holds the connection identity, the SQL, the bindings and the version of every table the query reads. A listener on every executed statement starts a new version for each table a write changed, after the commit.
- **Stale value:** `Cache::flexible` serves it and refreshes it after the response in an HTTP request. In a console command or a queue job the refresh runs at once.

### Limits

- **Store what is plain.** Return arrays and scalars from the callback, not Eloquent models, if the value is cached across deploys.
- **Old entries stay until they expire.** A bump does not delete them. Every entry has a finite window, so they expire by themselves.
- **A custom store that does not implement atomic locks** cannot run the cold-key lock. A cold key can then be computed by more than one caller. Every store that ships with Laravel supports locks.
- **The stale refresh uses `defer`.** It runs after the response, so a refresh that fails does not reach the caller.
- **Route responses have no stale window.** Only the fresh seconds apply, so no refresh runs after a route's response.
- **The route cache is tested on the array, file and SQLite database stores.** MySQL and PostgreSQL cache stores are not run by the test suite.
- **The model query cache has no stale window.** Only the fresh seconds apply. See the notes in [Cache a Model Query](#cache-a-model-query) for the changes it cannot see.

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
