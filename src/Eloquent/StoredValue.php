<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\FloatText;
use IonDonos\Reconcile\Exceptions\CannotDescribe;

/** @internal */
final class StoredValue
{
    /**
     * What is stored in a column of the record. One that it was read without stops the merge, because it isn't empty.
     */
    public static function of(Model $record, string $column): mixed
    {
        $stored = $record->getRawOriginal();

        return array_key_exists($column, $stored)
            ? $stored[$column]
            : throw CannotDescribe::field($record::class, $column, 'the record was read without it');
    }

    /**
     * Goes by what is stored: an event of the model can have taken the column off the record.
     */
    public static function isTrashed(Model $record): bool
    {
        $column = ModelDescriber::deletedAtColumn($record);

        if ($column !== null) {
            self::of($record, $column);
        }

        $stored = (clone $record)->setRawAttributes($record->getRawOriginal());

        return method_exists($stored, 'trashed') && $stored->trashed();
    }

    /**
     * A value from the database as a query can take it. PDO sends a float as text, and PHP drops digits there by its
     * precision setting.
     */
    public static function exact(mixed $value): mixed
    {
        return is_float($value) ? FloatText::of($value) : $value;
    }
}
