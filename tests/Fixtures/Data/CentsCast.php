<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

final class CentsCast implements Cast
{
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): int
    {
        return (int) ($value * 100);
    }
}
