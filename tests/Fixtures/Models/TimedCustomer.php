<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

/**
 * Eloquent takes two moments in the same second for equal, and doesn't save one over the other.
 */
class TimedCustomer extends Customer
{
    protected $table = 'customers';

    protected function casts(): array
    {
        return ['born_on' => 'datetime'];
    }
}
