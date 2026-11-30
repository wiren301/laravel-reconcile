<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use IonDonos\Reconcile\Tests\Fixtures\LinkedBy;

class FilteredCustomer extends Customer
{
    protected $table = 'customers';

    /** @return HasMany<Order, $this> */
    public function keyedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id')->whereNotNull('orders.customer_id');
    }

    /** @return HasOne<Profile, $this> */
    public function keyedProfile(): HasOne
    {
        return $this->hasOne(Profile::class, 'customer_id')->where('profiles.customer_id', '=', 1);
    }

    /** @return MorphMany<Comment, $this> */
    public function typedComments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable')->where('comments.commentable_type', 'customer');
    }

    /** @return MorphOne<Avatar, $this> */
    public function typedAvatar(): MorphOne
    {
        return $this->morphOne(Avatar::class, 'avatarable')->where('avatars.avatarable_type', 'customer');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function keyedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'customer_tag', 'customer_id')->wherePivot('customer_id', 1);
    }

    /** @return MorphToMany<Label, $this> */
    public function typedLabels(): MorphToMany
    {
        return $this->morphToMany(Label::class, 'labelable')->wherePivot('labelable_type', 'customer');
    }

    /** @return LinkedBy<Order, $this> */
    public function ordersLinkedByStatus(): LinkedBy
    {
        return new LinkedBy(Order::query(), $this, 'orders.customer_id', 'id', fn (Builder $query) => $query->where('orders.status', 'open')->whereNotNull('orders.status'));
    }

    /** @return LinkedBy<Order, $this> */
    public function ordersLinkedByList(): LinkedBy
    {
        return new LinkedBy(Order::query(), $this, 'orders.customer_id', 'id', fn (Builder $query) => $query->whereIn('orders.customer_id', [1, 2])->whereNotNull('orders.customer_id'));
    }

    /** @return LinkedBy<Order, $this> */
    public function ordersLinkedByGroup(): LinkedBy
    {
        return new LinkedBy(Order::query(), $this, 'orders.customer_id', 'id', fn (Builder $query) => $query
            ->where(fn (Builder $group) => $group->where('orders.customer_id', $this->id))
            ->whereNotNull('orders.customer_id'));
    }
}
