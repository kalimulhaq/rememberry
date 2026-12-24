<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Kalimulhaq\Rememberry\Concerns\RememberableByDemand;

/**
 * A model on the `split` test connection, which reads from a replica and writes to a primary.
 */
class SplitArticle extends Model
{
    use RememberableByDemand;

    protected $connection = 'split';

    protected $table = 'split_articles';

    protected $guarded = [];

    public $timestamps = false;
}
