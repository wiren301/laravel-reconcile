<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes\Parity;

use IonDonos\Reconcile\Attributes\Key;

final class AddressRecord
{
    public function __construct(#[Key] public string $line_1, public string $city) {}
}
