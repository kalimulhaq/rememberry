<?php

use Kalimulhaq\Rememberry\Support\AuthKeyScope;
use Kalimulhaq\Rememberry\Support\DefaultResponseProfile;

return [
    /*
    |--------------------------------------------------------------------------
    | Rememberry Switch
    |--------------------------------------------------------------------------
    |
    | Turns the cache off for the whole app. When it is off, every call runs its
    | callback and nothing is stored. Set REMEMBERRY_ENABLED=false to switch it
    | off without a code change.
    |
     */
    'enabled' => env('REMEMBERRY_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Cache Store
    |--------------------------------------------------------------------------
    |
    | The name of the cache store from config/cache.php. Leave it null to use the
    | default store. The store must keep values for the whole stale window, and
    | should support atomic locks (array, file, database, memcached and redis do).
    |
     */
    'store' => env('REMEMBERRY_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Key Prefix
    |--------------------------------------------------------------------------
    |
    | The first segment of every key and lock name this package writes.
    |
     */
    'prefix' => 'rememberry',

    /*
    |--------------------------------------------------------------------------
    | Default Windows
    |--------------------------------------------------------------------------
    |
    | `fresh`: seconds a value is served as is.
    | `stale`: seconds after that when the old value is still served while one
    | refresh runs after the response. After both windows the value is gone and
    | the next call computes it again.
    |
     */
    'fresh' => 60,

    'stale' => 60,

    /*
    |--------------------------------------------------------------------------
    | Single Computation Lock
    |--------------------------------------------------------------------------
    |
    | When there is no value yet, one call computes it and the others wait.
    | `hold`: seconds before the lock frees itself if its request dies.
    | `wait`: seconds a waiting call waits before it computes the value itself.
    |
     */
    'lock' => [
        'hold' => 60,
        'wait' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Null Results
    |--------------------------------------------------------------------------
    |
    | The cache store treats a null value as "nothing cached", so by default a
    | callback that returns null runs on every call. Set this to true to store
    | the result in a small wrapper so null is remembered too. A single call can
    | override this with its `cacheNull` argument.
    |
     */
    'cache_null' => false,

    /*
    |--------------------------------------------------------------------------
    | Key Scope
    |--------------------------------------------------------------------------
    |
    | A class that implements Kalimulhaq\Rememberry\Contracts\KeyScope. It adds
    | the "who is asking" part to every key, so one caller never gets another
    | caller's result. The default adds the default guard and the id of its
    | authenticated user, and nothing for a call marked as shared. Bind your own
    | class to add more, for example the company.
    |
     */
    'scope' => AuthKeyScope::class,

    /*
    |--------------------------------------------------------------------------
    | Namespaces
    |--------------------------------------------------------------------------
    |
    | One optional entry per cached call site, keyed by its exact namespace
    | string, for example 'stats.customers'. An entry can override `fresh` and
    | `stale`. A namespace with no entry uses the defaults above.
    |
     */
    'namespaces' => [
        // 'stats.customers' => ['fresh' => 60, 'stale' => 60],
    ],

    /*
    |--------------------------------------------------------------------------
    | Route Response Cache
    |--------------------------------------------------------------------------
    |
    | Used by the `rememberry.cache` route middleware. The kill switch above also
    | turns it off. A route sets its own window, for example 'rememberry.cache:300'.
    |
    | `profile`: a class that implements Kalimulhaq\Rememberry\Contracts\ResponseProfile.
    |   It decides which requests and which responses are cached.
    | `namespace`: the namespace of the entries. `php artisan rememberry:clear`
    |   starts new entries for it.
    | `fresh`: seconds a response is served as is. Null uses the default `fresh` above.
    |   A route can set its own. There is no stale window for a route.
    | `headers`: the response headers that are kept on a hit. Others are dropped. The
    |   default keeps the content, caching and security headers. A list you set replaces
    |   it, so keep the security headers your routes rely on.
    | `vary`: request headers that make a different entry, for example 'Accept-Language'.
    |   Whether the request asks for JSON always makes a different entry.
    | `max_bytes`: a larger body is returned but not stored. 0 turns the limit off.
    | `hit_header`: a response header that says `hit` or `miss`, for debugging.
    |   Null adds nothing.
    |
     */
    'responses' => [
        'profile' => DefaultResponseProfile::class,

        'namespace' => 'responses',

        'fresh' => null,

        'headers' => [
            'content-type',
            'content-language',
            'etag',
            'last-modified',
            'cache-control',
            'content-disposition',
            'content-security-policy',
            'content-security-policy-report-only',
            'x-content-type-options',
            'x-frame-options',
            'referrer-policy',
            'permissions-policy',
        ],

        'vary' => [],

        'max_bytes' => 1048576,

        'hit_header' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Query Cache
    |--------------------------------------------------------------------------
    |
    | Used by models that use the `Rememberable` or `RememberableByDemand` trait. The kill
    | switch above also turns it off. Nothing is cached for a model without a trait.
    |
    | `fresh`: seconds a query result is served. A query can set its own, for example
    |   `->cached(300)`, and an entry for the `queries` namespace in `namespaces` above
    |   overrides it for every query. There is no stale window for a query.
    | `max_rows`: a query that returns more rows is run, but its rows are not stored (a small
    |   marker is). 0 turns the limit off.
    | `exclude`: table names, written as in a query and without the table prefix, whose reads
    |   are never cached. Use it for tables that are written very often.
    | `watch_writes`: when true, every write made through Laravel starts new entries for the
    |   tables it changed, after the transaction commits. Set it to false only when you start
    |   new entries yourself with `Rememberry::bumpTable()`.
    |
    | A write made outside Laravel, by a trigger or by a cascading delete is not seen. The
    | `fresh` time is how long such a change can stay hidden, and `bumpTable()` or
    | `php artisan rememberry:clear queries` ends it at once.
    |
     */
    'queries' => [
        'fresh' => 60,

        'max_rows' => 1000,

        'exclude' => [],

        'watch_writes' => true,
    ],
];
