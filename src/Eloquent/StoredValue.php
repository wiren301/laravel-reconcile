<?php

namespace IonDonos\Reconcile\Eloquent;

final class StoredValue
{
    /**
     * A value from the database as a query can take it. PDO sends a float as text, and PHP drops digits there by its
     * precision setting.
     */
    public static function exact(mixed $value): mixed
    {
        return is_float($value) ? sprintf('%.*H', -1, $value) : $value;
    }
}
