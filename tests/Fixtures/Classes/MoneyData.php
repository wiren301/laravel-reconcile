<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final readonly class MoneyData
{
    public function __construct(private int $amount, private string $currency) {}
}
