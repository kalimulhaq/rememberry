<?php

namespace Kalimulhaq\Rememberry;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Kalimulhaq\Rememberry\Console\ClearCommand;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Kalimulhaq\Rememberry\Contracts\ResponseProfile;
use Kalimulhaq\Rememberry\Http\Middleware\CacheResponse;
use Kalimulhaq\Rememberry\Http\Middleware\DoNotCacheResponse;
use Kalimulhaq\Rememberry\Support\AuthKeyScope;
use Kalimulhaq\Rememberry\Support\DefaultResponseProfile;
use Kalimulhaq\Rememberry\Support\WriteWatcher;

class RememberryServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     */
    public function boot(): void
    {
        // The route middleware, so a route can say `rememberry.cache` or `rememberry.nocache`.
        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('rememberry.cache', CacheResponse::class);
        $router->aliasMiddleware('rememberry.nocache', DoNotCacheResponse::class);

        // Starts new entries for the tables a write changed, for the model query cache. The
        // `queries.watch_writes` config is read on every statement, so it can be changed at runtime.
        $this->app->make('events')->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            $this->app->make(WriteWatcher::class)->handle($event);
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/config.php' => config_path('rememberry.php'),
            ], 'config');

            $this->commands([ClearCommand::class]);
        }
    }

    /**
     * Register the application services.
     */
    public function register(): void
    {
        // Automatically apply the package configuration
        $this->mergeConfigFrom(__DIR__.'/../config/config.php', 'rememberry');

        // The scope class is read on every resolve, so a config change takes effect at once.
        $this->app->bind(KeyScope::class, function (Application $app) {
            return $app->make($app['config']->get('rememberry.scope', AuthKeyScope::class));
        });

        // The profile class is read on every resolve, like the scope.
        $this->app->bind(ResponseProfile::class, function (Application $app) {
            return $app->make($app['config']->get('rememberry.responses.profile', DefaultResponseProfile::class));
        });

        // The write watcher keeps the tables of an open transaction, so it lives for one request or job.
        $this->app->scoped(WriteWatcher::class);

        // Register the main class to use with the facade
        $this->app->singleton('rememberry', function (Application $app) {
            return $app->make(Rememberry::class);
        });
    }
}
