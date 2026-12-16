<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data\Parity;

use IonDonos\Reconcile\Attributes\Key;
use Spatie\LaravelData\Data;

final class AddressRecord extends Data
{
    public function __construct(#[Key] public string $line_1, public string $city) {}
}
