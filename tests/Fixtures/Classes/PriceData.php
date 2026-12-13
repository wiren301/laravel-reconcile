<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

class PriceData
{
    public function __construct(private int $amount, private string $currency) {}
}
