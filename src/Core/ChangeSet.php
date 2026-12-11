<?php

namespace IonDonos\Reconcile\Core;

use ArrayIterator;
use BackedEnum;
use Countable;
use DateTimeInterface;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, Change>
 */
final class ChangeSet implements Countable, IteratorAggregate
{
    /**
     * @param  list<Change>  $changes
     *
     * @internal
     */
    public function __construct(private readonly array $changes) {}

    /**
     * @return list<Change>
     */
    public function all(): array
    {
        return $this->changes;
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function count(): int
    {
        return count($this->changes);
    }

    /**
     * @param  callable(Change): bool  $keep
     */
    public function filter(callable $keep): self
    {
        return new self(array_values(array_filter($this->changes, $keep(...))));
    }

    public function find(string $path): ?Change
    {
        foreach ($this->changes as $change) {
            if ($change->path() === $path) {
                return $change;
            }
        }

        return null;
    }

    /**
     * @return list<array{path: string, kind: string, old: mixed, new: mixed}>
     */
    public function toArray(): array
    {
        return array_map(fn (Change $change): array => [
            'path' => $change->path(),
            'kind' => $change->kind->value,
            'old' => self::export($change->old),
            'new' => self::export($change->new),
        ], $this->changes);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->changes);
    }

    private static function export(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Snapshot => self::export($value->toArray()),
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d\TH:i:s.uP'),
            is_array($value) => array_map(self::export(...), $value),
            default => $value,
        };
    }
}
