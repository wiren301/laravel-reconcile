<?php

namespace IonDonos\Reconcile\Eloquent;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Exceptions\CannotDescribe;

/** @internal */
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

    public static function isEncrypted(string $cast): bool
    {
        return in_array(explode(':', strtolower($cast), 2)[0], ['encrypted', strtolower(AsEncryptedArrayObject::class), strtolower(AsEncryptedCollection::class)], true);
    }

    /**
     * Built-in and enum casts go through the model; a custom cast's column, and any accessor, is read as stored.
     *
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    public static function read(Model $model, array $columns): array
    {
        $attributes = $model->getAttributes();
        $casts = $model->getCasts();
        $values = [];

        foreach ($columns as $column) {
            $raw = array_key_exists($column, $attributes)
                ? $attributes[$column]
                : throw CannotDescribe::field($model::class, $column, 'the record was read without it');
            $cast = $casts[$column] ?? null;

            $values[$column] = $raw !== null && is_string($cast) && self::fieldType($cast) !== null
                ? Closure::bind(fn (): mixed => $model->castAttribute($column, $raw), null, Model::class)()
                : $raw;
        }

        return $values;
    }
}
