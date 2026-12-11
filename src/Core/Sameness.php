<?php

namespace IonDonos\Reconcile\Core;

use ArrayObject;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use JsonException;
use Stringable;

final class Sameness
{
    private const DATE_FORMATS = [
        'Y-m-d',
        'Y-m-d H:i:s',
        'Y-m-d H:i:s.u',
        'Y-m-d H:i:sP',
        'Y-m-d H:i:s.uP',
        'Y-m-d\TH:i:sP',
        'Y-m-d\TH:i:s.uP',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i:s.u',
    ];

    private const BOOLEAN_WORDS = [
        '1' => true, 'true' => true, 'yes' => true,
        '0' => false, 'false' => false, 'no' => false,
    ];

    /** @internal */
    public function __construct(private readonly TypeDefaults $defaults = new TypeDefaults) {}

    public function normalize(Field $field, mixed $value, string $class, string $path): mixed
    {
        if ($value === null) {
            if (! $field->nullable) {
                throw UnreadableValue::nullNotAllowed($class, $path);
            }

            return null;
        }

        if ($this->defaults->enabledFor($field->type)) {
            $value = $this->applyDefault($field, $value, $class, $path);
        }

        if ($value === null) {
            return null;
        }

        foreach ($field->rules as $rule) {
            $value = $rule->normalize($value);
        }

        return $value;
    }

    public function same(Field $field, mixed $a, mixed $b, string $class, string $path): bool
    {
        return $this->normalize($field, $a, $class, $path) === $this->normalize($field, $b, $class, $path);
    }

    /** @internal */
    public function itemKey(Shape $item, Snapshot $snapshot, string $class, string $path): ItemKey
    {
        $values = [];

        foreach ($item->key as $name) {
            $field = $item->field($name);
            $value = $this->normalize($field, $snapshot->value($name), $class, $path);

            if (! is_int($value) && ! is_string($value)) {
                throw $value === null
                    ? UnreadableValue::nullNotAllowed($class, $path.'.'.$name)
                    : UnreadableValue::for($class, $path.'.'.$name, $field->type, $value);
            }

            $values[] = $value;
        }

        return new ItemKey($values, $snapshot->group);
    }

    public function isEmpty(Field $field, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        $normalized = $this->normalize($field, $value, $field->name, $field->name);

        return $normalized === null || $normalized === '';
    }

    private function applyDefault(Field $field, mixed $value, string $class, string $path): mixed
    {
        $result = match ($field->type) {
            FieldType::Text => $this->text($value),
            FieldType::Integer => $this->integer($value),
            FieldType::Decimal => $this->decimal($value),
            FieldType::Boolean => $this->boolean($value),
            FieldType::Enum => $this->enum($value, $field->enum),
            FieldType::DateTime => $this->dateTime($value),
            FieldType::Json => $this->json($value),
            default => $value,
        };

        if ($result === null) {
            throw UnreadableValue::for($class, $path, $field->type, $value);
        }

        if ($result === '' && $field->nullable && $this->emptyIsNull($field->type)) {
            return null;
        }

        return $result;
    }

    private function emptyIsNull(FieldType $type): bool
    {
        return in_array($type, [FieldType::Text, FieldType::Integer, FieldType::Decimal], true);
    }

    /**
     * Each reader returns null for a value it cannot read.
     */
    private function text(mixed $value): ?string
    {
        if (is_float($value)) {
            $value = FloatText::of($value);
        } elseif (is_int($value) || $value instanceof Stringable) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        return preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value);
    }

    private function integer(mixed $value): int|string|null
    {
        if (is_int($value)) {
            return $value;
        }

        if ($value === '') {
            return '';
        }

        if (! is_string($value) || preg_match('/^-?\d+$/', $value) !== 1) {
            return null;
        }

        $int = (int) $value;
        $digits = ltrim(ltrim($value, '-'), '0');

        return ($digits === '' ? '0' : $digits) === ltrim((string) $int, '-') ? $int : null;
    }

    private function decimal(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            $value = is_finite($value) ? FloatText::of($value) : null;
        }

        if (! is_string($value)) {
            return null;
        }

        if ($value === '') {
            return '';
        }

        $number = '(\d+(?:\.\d*)?|\.\d+)';

        if (preg_match('/^([+-]?)'.$number.'[eE]([+-]?\d+)$/', $value, $e) === 1) {
            $value = $this->expandExponent($e[1], $e[2], (int) $e[3]);

            if ($value === null) {
                return null;
            }
        }

        if (preg_match('/^([+-]?)'.$number.'$/', $value, $m) !== 1) {
            return null;
        }

        [$whole, $fraction] = explode('.', $m[2].'.', 2);
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = rtrim($fraction, '.0');
        $isZero = $whole === '0' && $fraction === '';

        return ($m[1] === '-' && ! $isZero ? '-' : '').$whole.($fraction === '' ? '' : '.'.$fraction);
    }

    /**
     * Moves the decimal point in the digits, so the value never passes through a float.
     */
    private function expandExponent(string $sign, string $mantissa, int $exponent): ?string
    {
        if (abs($exponent) > 1000) {
            return null;
        }

        [$whole, $fraction] = explode('.', $mantissa.'.', 2);
        $fraction = rtrim($fraction, '.');
        $digits = $whole.$fraction;
        $point = strlen($whole) + $exponent;

        if ($point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }

        if ($point >= strlen($digits)) {
            return $sign.$digits.str_repeat('0', $point - strlen($digits));
        }

        return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
    }

    private function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === 0) {
            return $value === 1;
        }

        return is_string($value) ? (self::BOOLEAN_WORDS[strtolower($value)] ?? null) : null;
    }

    /**
     * @param  class-string<BackedEnum>|null  $enum
     */
    private function enum(mixed $value, ?string $enum): int|string|null
    {
        if ($enum === null) {
            return null;
        }

        if ($value instanceof $enum) {
            return $value->value;
        }

        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        foreach ($enum::cases() as $case) {
            if ((string) $case->value === (string) $value) {
                return $case->value;
            }
        }

        return null;
    }

    private function dateTime(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s.u');
        }

        if (is_int($value)) {
            return $this->dateTime(new DateTimeImmutable('@'.$value));
        }

        if (! is_string($value)) {
            return null;
        }

        $zone = new DateTimeZone(date_default_timezone_get());

        foreach (self::DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value, $zone);

            if ($date !== false && DateTimeImmutable::getLastErrors() === false) {
                return $this->dateTime($date);
            }
        }

        return null;
    }

    private function json(mixed $value): ?string
    {
        try {
            if (is_string($value)) {
                $value = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
            } elseif (! is_array($value) && ! $value instanceof \stdClass && ! $value instanceof ArrayObject && ! $value instanceof \JsonSerializable) {
                return null;
            } else {
                $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            }

            return json_encode(
                $this->sortKeys($value),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException) {
            return null;
        }
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map($this->sortKeys(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
