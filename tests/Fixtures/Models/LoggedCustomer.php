<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use IonDonos\Reconcile\Eloquent\LogsChanges;

class LoggedCustomer extends Customer
{
    use LogsChanges;

    protected $table = 'customers';

    public function getForeignKey(): string
    {
        return 'customer_id';
    }

    /** @return HasMany<LoggedOrder, $this> */
    public function loggedOrders(): HasMany
    {
        return $this->hasMany(LoggedOrder::class);
    }
}
