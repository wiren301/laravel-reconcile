<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CountedOrder extends Order
{
    protected $table = 'orders';

    protected $withCount = ['customer'];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
