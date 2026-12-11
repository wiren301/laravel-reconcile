<?php

namespace IonDonos\Reconcile\Eloquent;

use IonDonos\Reconcile\Core\FieldType;

/**
 * Tells whether a column can hold a key that came from outside. PostgreSQL fails a query on one it can't hold, and the
 * transaction around it, and cuts text off at a NUL byte.
 *
 * @internal
 */
final class KeyTypes
{
    private const TEXT = ['char', 'varchar', 'bpchar', 'text', 'citext'];

    // PostgreSQL's names only: other databases use "int" for larger ranges too, and don't find a number outside it.
    private const BITS = ['int2' => 16, 'int4' => 32];

    public static function accepts(string $typeName, string $type, int|string $key): bool
    {
        $name = strtolower($typeName);
        $text = (string) $key;

        return match (true) {
            ColumnTypes::fieldType($typeName, $type) === FieldType::Integer => self::isWholeNumber($text, self::BITS[$name] ?? 64),
            $name === 'uuid' => preg_match('/^[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}$/iD', $text) === 1,
            in_array($name, self::TEXT, true) => ! str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8'),
            default => true,
        };
    }

    private static function isWholeNumber(string $text, int $bits): bool
    {
        if (! is_numeric($text) || preg_match('/^-?\d+$/D', $text) !== 1) {
            return false;
        }

        // A number PHP can't hold becomes a float here.
        $number = $text + 0;

        return is_int($number) && ($bits === 64 || ($number >= -(2 ** ($bits - 1)) && $number < 2 ** ($bits - 1)));
    }
}
