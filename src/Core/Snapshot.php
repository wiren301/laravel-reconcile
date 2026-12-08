<?php

namespace IonDonos\Reconcile\Core;

final readonly class Snapshot
{
    /**
     * @param  array<string, mixed>  $values
     * @param  string|null  $group  items of a list only pair within the same group, whatever their keys are
     */
    public function __construct(
        public Shape $shape,
        public array $values,
        public ?object $source = null,
        public ?string $group = null,
    ) {}

    public function value(string $field): mixed
    {
        return $this->values[$field] ?? null;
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
