<?php

namespace IonDonos\Reconcile\Rules;

use Attribute;
use IonDonos\Reconcile\Core\Rule;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class IgnoreCase implements Rule
{
    public function normalize(mixed $value): mixed
    {
        return is_string($value) ? mb_strtolower($value) : $value;
    }
}
