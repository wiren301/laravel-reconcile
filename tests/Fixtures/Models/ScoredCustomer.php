<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

/**
 * Eloquent takes two floats that are almost the same for equal, and doesn't save one over the other.
 */
class ScoredCustomer extends Customer
{
    protected $table = 'customers';

    protected function casts(): array
    {
        return ['score' => 'float'];
    }
}
