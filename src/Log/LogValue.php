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

    /**
     * A key as text can hold it, and still another text for every key. Null for something that can't be a key.
     */
    public static function key(mixed $key): int|string|null
    {
        $key = match (true) {
            $key instanceof BackedEnum => $key->value,
            $key instanceof Stringable => (string) $key,
            default => $key,
        };

        return match (true) {
            is_int($key) => $key,
            is_string($key) => mb_check_encoding($key, 'UTF-8') ? $key : bin2hex($key),
            default => null,
        };
    }

    /**
     * A key out of a column of text, or from a connection that gives numbers as text.
     */
    public static function storedKey(mixed $key): int|string|null
    {
        return is_string($key) && (string) (int) $key === $key ? (int) $key : self::key($key);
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
