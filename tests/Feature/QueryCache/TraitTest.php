<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Database\Eloquent\Model;
use Kalimulhaq\Rememberry\Concerns\Rememberable;
use Kalimulhaq\Rememberry\Concerns\RememberableByDemand;
use Kalimulhaq\Rememberry\Database\RememberingBuilder;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Support\QueryNamespaces;
use Kalimulhaq\Rememberry\Support\WriteWatcher;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Tag;

/**
 * Covers the two model traits and the way the package is wired into the application.
 */
class TraitTest extends QueryCacheCase
{
    public function test_both_traits_give_the_model_a_remembering_builder(): void
    {
        $this->assertInstanceOf(RememberingBuilder::class, Article::query()->getQuery());
        $this->assertInstanceOf(RememberingBuilder::class, Tag::query()->getQuery());
    }

    public function test_a_model_without_a_trait_has_the_plain_builder(): void
    {
        $plain = new class extends Model
        {
            protected $table = 'authors';
        };

        $this->assertNotInstanceOf(RememberingBuilder::class, $plain->newQuery()->getQuery());
        $this->assertFalse(method_exists($plain->newQuery()->getQuery(), 'cached'));
    }

    public function test_the_on_demand_trait_starts_with_the_cache_off_and_rememberable_with_it_on(): void
    {
        Tag::create(['name' => 'php']);
        Article::create(['title' => 'A']);
        $this->forgetSql();

        Article::query()->get();
        Article::query()->get();
        Tag::query()->get();
        Tag::query()->get();

        $this->assertSame(2, $this->reads('articles'));
        $this->assertSame(1, $this->reads('tags'));
    }

    public function test_a_model_that_uses_both_traits_cannot_be_loaded(): void
    {
        $code = <<<'PHP'
        require $argv[1].'/vendor/autoload.php';
        class Both extends Illuminate\Database\Eloquent\Model {
            use Kalimulhaq\Rememberry\Concerns\Rememberable;
            use Kalimulhaq\Rememberry\Concerns\RememberableByDemand;
        }
        echo 'loaded';
        PHP;

        $output = [];
        exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg(dirname(__DIR__, 3)).' 2>&1', $output, $status);

        $this->assertNotSame(0, $status);
        $this->assertStringNotContainsString('loaded', implode("\n", $output));
        $this->assertStringContainsString('collision', implode("\n", $output));
    }

    public function test_a_model_that_uses_one_trait_alone_loads(): void
    {
        $this->assertContains(Rememberable::class, class_uses(Tag::class));
        $this->assertContains(RememberableByDemand::class, class_uses(Article::class));
        $this->assertContains(RememberableByDemand::class, class_uses(Rememberable::class));
    }

    public function test_the_write_watcher_is_one_service_per_scope(): void
    {
        $this->assertSame($this->watcherInstance(), $this->watcherInstance());

        $first = $this->watcherInstance();
        $this->app->forgetScopedInstances();

        $this->assertNotSame($first, $this->app->make(WriteWatcher::class));
    }

    public function test_bump_table_and_version_are_on_the_facade(): void
    {
        $before = $this->tableVersion('articles');

        Rememberry::bumpTable('articles');

        $this->assertNotSame($before, Rememberry::version(QueryNamespaces::table('testing', ':memory:', 'rememberry_articles')));
    }
}
