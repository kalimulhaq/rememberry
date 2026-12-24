<?php

namespace Kalimulhaq\Rememberry;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Kalimulhaq\Rememberry\Support\AuthKeyScope;

class RememberryServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/config.php' => config_path('rememberry.php'),
            ], 'config');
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

        // Register the main class to use with the facade
        $this->app->singleton('rememberry', function (Application $app) {
            return $app->make(Rememberry::class);
        });
    }
}
