<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class AddressData
{
    public function __construct(public string $line, public ?string $city) {}
}
