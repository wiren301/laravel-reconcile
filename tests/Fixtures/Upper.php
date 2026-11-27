<?php

namespace IonDonos\Reconcile\Tests\Fixtures;

use IonDonos\Reconcile\Core\Rule;

final class Upper implements Rule
{
    public function normalize(mixed $value): mixed
    {
        return is_string($value) ? strtoupper($value) : $value;
    }
}
