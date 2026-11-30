<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes\Parity;

use IonDonos\Reconcile\Attributes\Key;

final class OrderRecord
{
    public function __construct(#[Key] public int $id, public string $status, public bool $archived) {}
}
