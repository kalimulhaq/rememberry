<?php

namespace Kalimulhaq\Rememberry\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Kalimulhaq\Rememberry\RememberryServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * The directory of the `file` cache store. It is new for every test and removed afterwards.
     */
    protected string $fileCachePath = '';

    protected function getPackageProviders($app): array
    {
        return [
            RememberryServiceProvider::class,
        ];
    }

    /**
     * Use an in-memory SQLite database, and one cache store per driver the package must support.
     */
    protected function defineEnvironment($app): void
    {
        $this->fileCachePath = sys_get_temp_dir().'/rememberry-tests-'.bin2hex(random_bytes(6));

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => 'rememberry_',
        ]);

        // `serialize` makes the array store behave like a real store: values are copied, not shared.
        $app['config']->set('cache.stores.array-serialized', ['driver' => 'array', 'serialize' => true]);
        $app['config']->set('cache.stores.file-test', ['driver' => 'file', 'path' => $this->fileCachePath]);
        $app['config']->set('cache.stores.database-test', [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'cache',
            'lock_table' => 'cache_locks',
        ]);
    }

    /**
     * The tables of the `database` cache store.
     */
    protected function defineDatabaseMigrations(): void
    {
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if ($this->fileCachePath !== '' && is_dir($this->fileCachePath)) {
            $this->app['files']->deleteDirectory($this->fileCachePath);
        }

        parent::tearDown();
    }

    /**
     * Every cache store the package must work on, by the store name in the test config.
     *
     * @return array<string, array{0: string}>
     */
    public static function stores(): array
    {
        return [
            'array' => ['array-serialized'],
            'file' => ['file-test'],
            'database' => ['database-test'],
        ];
    }

    protected function useStore(string $store): void
    {
        config()->set('rememberry.store', $store);
    }

    /**
     * Moves the clock forward. Every cache store reads the time from Carbon.
     */
    protected function travelSeconds(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    /**
     * Runs the refreshes that `Cache::flexible` deferred until after the response.
     */
    protected function runDeferred(): void
    {
        defer()->invoke();
    }
}
