<?php

namespace IonDonos\Reconcile\Core;

use IonDonos\Reconcile\Exceptions\UnreadableValue;

final readonly class Snapshot
{
    /**
     * @param  array<string, mixed>  $values
     * @param  string|null  $group  items of a list only pair within the same group, whatever their keys are
     * @param  list<string>  $missing  fields that the source says nothing about, which is not the same as having no value
     */
    public function __construct(
        public Shape $shape,
        public array $values,
        public ?object $source = null,
        public ?string $group = null,
        public array $missing = [],
    ) {}

    public function value(string $field): mixed
    {
        return $this->values[$field] ?? null;
    }

    public function isMissing(string $field): bool
    {
        return in_array($field, $this->missing, true);
    }

    /**
     * A list of records as a describer gave it. Anything else than null or a list of snapshots stops, because leaving it
     * out would look like a list without changes.
     *
     * @return list<self>
     *
     * @internal
     */
    public static function listOf(mixed $items, string $class, string $path): array
    {
        if ($items !== null && ! is_array($items)) {
            throw UnreadableValue::for($class, $path, FieldType::RecordList, $items);
        }

        return array_map(
            fn (mixed $item): self => $item instanceof self ? $item : throw UnreadableValue::noSnapshot($class, $path, $item),
            array_values($items ?? []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_map(self::export(...), $this->values);
    }

    private static function export(mixed $value): mixed
    {
        if ($value instanceof self) {
            return $value->toArray();
        }

        return is_array($value) ? array_map(self::export(...), $value) : $value;
    }
}
