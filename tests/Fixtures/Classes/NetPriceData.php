<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

/**
 * Has a constructor of its own.
 */
class NetPriceData extends PriceData
{
    public function __construct(int $amount)
    {
        parent::__construct($amount, 'EUR');
    }
}
