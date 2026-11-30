<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Closure;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Expression;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Tests\Fixtures\ShoutCast;
use IonDonos\Reconcile\Tests\Fixtures\Status;

class Customer extends Model
{
    use Reconcilable, SoftDeletes;

    public static ?Closure $configure = null;

    protected $guarded = [];

    protected $hidden = ['secret'];

    public function reconcile(Reconciliation $r): Reconciliation
    {
        $r->rule('email', new IgnoreCase);

        if (self::$configure !== null) {
            (self::$configure)($r);
        }

        return $r;
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'vip' => 'bool',
            'status' => Status::class,
            'born_on' => 'date',
            'settings' => 'array',
            'private_note' => 'encrypted',
            'nickname' => ShoutCast::class,
        ];
    }

    /**
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::make(get: fn (string $value): string => ucfirst($value));
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<Order, $this> */
    public function paidOrders(): HasMany
    {
        return $this->hasMany(Order::class)->where('status', 'paid');
    }

    /** @return HasOne<Order, $this> */
    public function latestOrder(): HasOne
    {
        return $this->hasOne(Order::class)->latestOfMany();
    }

    /** @return BelongsTo<Customer, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<Order, $this> */
    public function ordersOfMerged(): HasMany
    {
        return $this->mergedInto?->mergedInto === null ? $this->hasMany(Order::class) : $this->hasMany(Order::class)->latest();
    }

    /** @return HasMany<Order, $this> */
    public function ordersFilteredForVip(): HasMany
    {
        return $this->mergedInto?->vip ? $this->hasMany(Order::class)->where('status', 'open') : $this->hasMany(Order::class);
    }

    /** @return HasMany<Tag, $this> */
    public function tagsByPhone(): HasMany
    {
        return $this->hasMany(Tag::class, 'name', 'phone');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('role');
    }

    /** @return BelongsToMany<Tag, $this, SealedTag> */
    public function sealedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->using(SealedTag::class)->withPivot('role');
    }

    /** @return BelongsToMany<Tag, $this, CastTag> */
    public function castTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->using(CastTag::class)->withPivot('role');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function computedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot(new Expression('upper(role) as role'));
    }

    /** @return BelongsToMany<Tag, $this> */
    public function stampedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('role')->withTimestamps();
    }

    /** @return BelongsToMany<Tag, $this> */
    public function customStampedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('role')->withTimestamps('linked_at', 'relinked_at');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function datedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('created_at');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function buyerTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->wherePivot('role', 'buyer');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function ownedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivotValue('role', 'owner');
    }

    /** @return HasMany<Address, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /** @return HasMany<CastAddress, $this> */
    public function castAddresses(): HasMany
    {
        return $this->hasMany(CastAddress::class);
    }

    /** @return HasOne<Profile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    /** @return MorphMany<Comment, $this> */
    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    /** @return MorphOne<Avatar, $this> */
    public function avatar(): MorphOne
    {
        return $this->morphOne(Avatar::class, 'avatarable');
    }

    /** @return MorphToMany<Label, $this> */
    public function labels(): MorphToMany
    {
        return $this->morphToMany(Label::class, 'labelable');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referrer_id');
    }
}
