<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data\Parity;

use Spatie\LaravelData\Data;

final class ProfileRecord extends Data
{
    public function __construct(public ?string $bio) {}
}
