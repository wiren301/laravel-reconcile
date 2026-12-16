<?php

namespace IonDonos\Reconcile\Log;

use BackedEnum;
use DateTimeInterface;
use JsonException;
use Stringable;

/**
 * A value as a log can keep it, which is as JSON.
 *
 * @internal
 */
final class LogValue
{
    public static function of(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value) => $value,
            is_float($value) => is_finite($value) ? $value : (string) $value,
            is_string($value) => mb_check_encoding($value, 'UTF-8') ? $value : sprintf('binary data, %d byte%s', strlen($value), strlen($value) === 1 ? '' : 's'),
            is_resource($value) => 'binary data',
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d\TH:i:s.uP'),
            $value instanceof Stringable => self::of((string) $value),
            default => self::decoded($value),
        };
    }

    private static function decoded(mixed $value): mixed
    {
        try {
            return json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'a value of type '.get_debug_type($value);
        }
    }
}
