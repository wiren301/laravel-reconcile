<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

final class AddressInfo extends Data
{
    public function __construct(public string $street, public string|Optional|null $city) {}
}
