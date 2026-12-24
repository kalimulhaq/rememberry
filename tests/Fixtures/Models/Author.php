<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kalimulhaq\Rememberry\Concerns\RememberableByDemand;

/**
 * A model that caches a query only when `->cached()` is written.
 */
class Author extends Model
{
    use RememberableByDemand;

    protected $table = 'authors';

    protected $guarded = [];

    public $timestamps = false;

    /**
     * @return HasMany<Article, $this>
     */
    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }
}
