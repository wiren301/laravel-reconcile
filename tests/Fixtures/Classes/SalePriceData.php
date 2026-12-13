<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

/**
 * Takes the constructor of its parent, and has a property that the parent has too.
 */
class SalePriceData extends PriceData
{
    private string $currency = 'of the sale';
}
