<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data\Parity;

use IonDonos\Reconcile\Attributes\Key;
use Spatie\LaravelData\Data;

final class OrderRecord extends Data
{
    public function __construct(#[Key] public int $id, public string $status, public bool $archived) {}
}
