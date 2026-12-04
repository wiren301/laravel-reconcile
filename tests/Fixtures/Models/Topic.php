<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;

/**
 * The inverse side of a morph pivot: two relations over the same columns of one table, each with its own type of row.
 */
class Topic extends Model
{
    use Reconcilable;

    public static ?Closure $configure = null;

    public $timestamps = false;

    protected $guarded = [];

    public function reconcile(Reconciliation $r): Reconciliation
    {
        if (self::$configure !== null) {
            (self::$configure)($r);
        }

        return $r;
    }

    /** @return MorphToMany<Post, $this> */
    public function posts(): MorphToMany
    {
        return $this->morphedByMany(Post::class, 'topicable');
    }

    /** @return MorphToMany<Video, $this> */
    public function videos(): MorphToMany
    {
        return $this->morphedByMany(Video::class, 'topicable');
    }
}
