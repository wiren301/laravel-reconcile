<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;

/**
 * Points at its own table, and is pointed at in every way a foreign key can.
 */
class Member extends Model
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

    /** @return HasMany<Member, $this> */
    public function referrals(): HasMany
    {
        return $this->hasMany(Member::class, 'referrer_id');
    }

    /** @return HasOne<Member, $this> */
    public function referral(): HasOne
    {
        return $this->hasOne(Member::class, 'referrer_id');
    }

    /** @return BelongsToMany<Member, $this> */
    public function friends(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'member_links', 'member_id', 'friend_id');
    }

    /** @return BelongsToMany<Member, $this> */
    public function friendOf(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'member_links', 'friend_id', 'member_id');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function rankedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'member_ranks')->withPivot('position');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tagsByCode(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'member_ranks', 'member_id', 'tag_id', 'code');
    }

    /** @return HasMany<Badge, $this> */
    public function badges(): HasMany
    {
        return $this->hasMany(Badge::class, 'member_code', 'code');
    }

    /** @return HasMany<Seat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class);
    }

    /** @return HasMany<Game, $this> */
    public function homeGames(): HasMany
    {
        return $this->hasMany(Game::class, 'home_id');
    }

    /** @return HasMany<Game, $this> */
    public function awayGames(): HasMany
    {
        return $this->hasMany(Game::class, 'away_id');
    }
}
