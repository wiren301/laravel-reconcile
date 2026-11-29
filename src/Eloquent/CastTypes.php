<?php

namespace IonDonos\Reconcile\Eloquent;

use BackedEnum;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use IonDonos\Reconcile\Core\FieldType;

final class CastTypes
{
    private const JSON_CLASSES = [AsArrayObject::class, AsCollection::class, AsEncryptedArrayObject::class, AsEncryptedCollection::class];

    /**
     * Null for a custom cast class, whose stored value is not the cast's output.
     */
    public static function fieldType(string $cast): ?FieldType
    {
        if (in_array($cast, self::JSON_CLASSES, true)) {
            return FieldType::Json;
        }

        if (enum_exists($cast)) {
            return is_a($cast, BackedEnum::class, true) ? FieldType::Enum : null;
        }

        $name = strtolower($cast);
        $base = explode(':', $name, 2)[0];

        return match (true) {
            in_array($name, ['int', 'integer'], true) => FieldType::Integer,
            in_array($name, ['real', 'float', 'double'], true) || $base === 'decimal' => FieldType::Decimal,
            in_array($name, ['bool', 'boolean'], true) => FieldType::Boolean,
            in_array($name, ['date', 'datetime', 'immutable_date', 'immutable_datetime', 'timestamp'], true),
            in_array($base, ['date', 'datetime', 'immutable_date', 'immutable_datetime'], true) => FieldType::DateTime,
            in_array($name, ['array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:collection', 'encrypted:object'], true) => FieldType::Json,
            in_array($name, ['string', 'encrypted', 'hashed'], true) => FieldType::Text,
            default => null,
        };
    }
}
