<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final readonly class InvoiceData
{
    public function __construct(public int $id, public MoneyData $total) {}
}
