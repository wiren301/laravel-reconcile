<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use IonDonos\Reconcile\Attributes\Key;

final class OrderData
{
    public function __construct(#[Key] public int $id, public string $status) {}
}
