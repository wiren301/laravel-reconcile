<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final readonly class BasketData
{
    public function __construct(public PriceData $price) {}
}
