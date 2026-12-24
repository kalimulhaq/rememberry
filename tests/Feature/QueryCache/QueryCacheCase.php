<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kalimulhaq\Rememberry\Rememberry;
use Kalimulhaq\Rememberry\Support\QueryNamespaces;
use Kalimulhaq\Rememberry\Support\WriteWatcher;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Author;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * The base of the model query cache tests: the fixture tables, a log of the SQL that reached the
 * database, and a spy on the version bumps.
 */
abstract class QueryCacheCase extends TestCase
{
    /**
     * @var list<string>
     */
    protected array $sql = [];

    /**
     * @var list<string> The namespaces that were bumped, in order.
     */
    protected array $bumps = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useStore('array-serialized');

        DB::listen(function ($query) {
            $this->sql[] = $query->sql;
        });
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::create('authors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->foreignId('author_id')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->integer('views')->default(0);
            $table->softDeletes();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('article_tag', function (Blueprint $table) {
            $table->foreignId('article_id');
            $table->foreignId('tag_id');
        });
    }

    /**
     * Counts the `select` statements that read a table since the last call to `forgetSql()`.
     */
    protected function reads(string $table = 'articles'): int
    {
        return count(array_filter(
            $this->sql,
            fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, '"rememberry_'.$table.'"'),
        ));
    }

    /**
     * Counts every `select` statement since the last call to `forgetSql()`, whatever table it reads.
     */
    protected function totalReads(): int
    {
        return count(array_filter($this->sql, fn (string $sql) => str_starts_with($sql, 'select')));
    }

    protected function forgetSql(): void
    {
        $this->sql = [];
    }

    /**
     * Records every bump instead of hiding it, from now on. The bumps still reach the cache.
     */
    protected function spyOnBumps(): void
    {
        $this->bumps = [];

        $this->app->bind(Rememberry::class, function ($app) {
            return new class($app['cache'], $app['config'], $app, $this) extends Rememberry
            {
                public function __construct($cache, $config, $container, protected QueryCacheCase $test)
                {
                    parent::__construct($cache, $config, $container);
                }

                public function bump(string $namespace): void
                {
                    $this->test->recordBump($namespace);

                    parent::bump($namespace);
                }
            };
        });

        // The watcher is made once per scope, and the migrations already made one.
        $this->app->forgetScopedInstances();
    }

    public function recordBump(string $namespace): void
    {
        $this->bumps[] = $namespace;
    }

    /**
     * How many times a table's namespace was bumped, as seen by the spy.
     */
    protected function bumpsOf(string $table): int
    {
        $namespace = QueryNamespaces::table('testing', ':memory:', 'rememberry_'.$table);

        return count(array_filter($this->bumps, fn (string $bump) => $bump === $namespace));
    }

    protected function tableVersion(string $table): string
    {
        return app(Rememberry::class)->version(QueryNamespaces::table('testing', ':memory:', 'rememberry_'.$table));
    }

    protected function seedArticles(): void
    {
        $ada = Author::create(['name' => 'Ada']);
        $bob = Author::create(['name' => 'Bob']);

        Article::create(['title' => 'First', 'author_id' => $ada->id, 'views' => 5]);
        Article::create(['title' => 'Second', 'author_id' => $ada->id, 'views' => 10]);
        Article::create(['title' => 'Third', 'author_id' => $bob->id, 'views' => 15]);

        $this->forgetSql();
    }

    protected function watcherInstance(): WriteWatcher
    {
        return $this->app->make(WriteWatcher::class);
    }
}
