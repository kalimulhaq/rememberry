<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Kalimulhaq\Rememberry\Concerns\Rememberable;

/**
 * A model that caches every read, unless `->withoutCache()` is written.
 */
class Tag extends Model
{
    use Rememberable;

    protected $table = 'tags';

    protected $guarded = [];

    public $timestamps = false;
}
