<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Spatie\LaravelData\Resource;

final class NoConstructorInfo extends Resource
{
    public string $name;

    public ?string $city;
}
