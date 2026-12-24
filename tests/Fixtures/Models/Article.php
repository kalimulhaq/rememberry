<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Kalimulhaq\Rememberry\Concerns\RememberableByDemand;

/**
 * A model that caches a query only when `->cached()` is written, with soft deletes.
 */
class Article extends Model
{
    use RememberableByDemand;
    use SoftDeletes;

    protected $table = 'articles';

    protected $guarded = [];

    public $timestamps = false;

    /**
     * @return BelongsTo<Author, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'article_tag');
    }
}
