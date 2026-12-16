<?php

namespace IonDonos\Reconcile\Core;

use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\ClassMismatch;
use IonDonos\Reconcile\Exceptions\DuplicateKey;
use IonDonos\Reconcile\Exceptions\UnreadableValue;

/** @internal */
final class Diff
{
    public function __construct(private readonly Sameness $sameness) {}

    public function between(Snapshot $before, Snapshot $after): ChangeSet
    {
        if ($before->shape->name !== $after->shape->name) {
            throw ClassMismatch::between($before->shape->name, $after->shape->name);
        }

        $changes = [];
        $this->walk($before, $after, [], $before->shape->name, $changes);

        return new ChangeSet($changes);
    }

    /**
     * @param  list<string|ItemKey>  $segments
     * @param  list<Change>  $changes
     */
    private function walk(Snapshot $before, Snapshot $after, array $segments, string $class, array &$changes): void
    {
        foreach ($before->shape->fields as $field) {
            if ($after->isMissing($field->name)) {
                continue;
            }

            $path = [...$segments, $field->name];
            $old = $before->value($field->name);
            $new = $after->value($field->name);
            $kind = $before->isMissing($field->name) ? ChangeKind::Added : ChangeKind::Changed;

            match ($field->type) {
                FieldType::Record => $this->record($field, $old, $new, $kind, $path, $class, $changes),
                FieldType::RecordList => $this->recordList($field, $old, $new, $path, $class, $changes),
                FieldType::ValueList => $this->valueList($field, $old, $new, $path, $class, $changes),
                default => $this->scalar($field, $old, $new, $kind, $path, $class, $changes),
            };
        }
    }

    /**
     * @param  list<string|ItemKey>  $path
     * @param  list<Change>  $changes
     */
    private function scalar(Field $field, mixed $old, mixed $new, ChangeKind $kind, array $path, string $class, array &$changes): void
    {
        $isSame = $kind === ChangeKind::Added
            ? in_array($this->sameness->normalize($field, $new, $class, Change::render($path)), [null, ''], true)
            : $this->sameness->same($field, $old, $new, $class, Change::render($path));

        if (! $isSame) {
            $changes[] = new Change($path, $kind, $old, $new, $field);
        }
    }

    /**
     * @param  list<string|ItemKey>  $path
     * @param  list<Change>  $changes
     */
    private function record(Field $field, mixed $old, mixed $new, ChangeKind $kind, array $path, string $class, array &$changes): void
    {
        foreach ([$old, $new] as $value) {
            if ($value !== null && ! $value instanceof Snapshot) {
                throw UnreadableValue::noSnapshot($class, Change::render($path), $value);
            }
        }

        if ($old instanceof Snapshot && $new instanceof Snapshot && $old->shape->name === $new->shape->name) {
            $this->walk($old, $new, $path, $class, $changes);
        } elseif ($old !== null || $new !== null) {
            $changes[] = new Change($path, $kind, $old, $new, $field);
        }
    }

    /**
     * @param  list<string|ItemKey>  $path
     * @param  list<Change>  $changes
     */
    private function recordList(Field $field, mixed $old, mixed $new, array $path, string $class, array &$changes): void
    {
        $item = $field->shape ?? throw CannotDescribe::field($class, Change::render($path), 'it has no item shape');
        $before = $this->index($item, $old, $class, $path);
        $after = $this->index($item, $new, $class, $path);

        foreach ($before as $id => [$key, $snapshot]) {
            $new = $after[$id][1] ?? null;

            if ($new === null) {
                $changes[] = new Change([...$path, $key], ChangeKind::Removed, $snapshot, null, $field);
            } elseif ($new->shape->name !== $snapshot->shape->name) {
                $changes[] = new Change([...$path, $key], ChangeKind::Changed, $snapshot, $new, $field);
            } else {
                $this->walk($snapshot, $new, [...$path, $key], $class, $changes);
            }
        }

        foreach ($after as $id => [$key, $snapshot]) {
            if (! isset($before[$id])) {
                $changes[] = new Change([...$path, $key], ChangeKind::Added, null, $snapshot, $field);
            }
        }
    }

    /**
     * @param  list<string|ItemKey>  $path
     * @param  list<Change>  $changes
     */
    private function valueList(Field $field, mixed $old, mixed $new, array $path, string $class, array &$changes): void
    {
        $itemField = new Field($field->name, $field->itemType ?? FieldType::Text, false, $field->rules, enum: $field->enum);
        $before = $this->values($itemField, $old, $class, $path);
        $after = $this->values($itemField, $new, $class, $path);

        foreach ($before as $id => [$key, $value]) {
            if (! isset($after[$id])) {
                $changes[] = new Change([...$path, $key], ChangeKind::Removed, $value, null, $field);
            }
        }

        foreach ($after as $id => [$key, $value]) {
            if (! isset($before[$id])) {
                $changes[] = new Change([...$path, $key], ChangeKind::Added, null, $value, $field);
            }
        }
    }

    /**
     * @param  list<string|ItemKey>  $path
     * @return array<string, array{ItemKey, Snapshot}>
     */
    private function index(Shape $item, mixed $items, string $class, array $path): array
    {
        $indexed = [];

        foreach (Snapshot::listOf($items, $class, Change::render($path)) as $snapshot) {
            $key = $this->sameness->itemKey($item, $snapshot, $class, Change::render($path));

            if (isset($indexed[$key->id()])) {
                throw DuplicateKey::in($class, Change::render($path), $key->label());
            }

            $indexed[$key->id()] = [$key, $snapshot];
        }

        return $indexed;
    }

    /**
     * @param  list<string|ItemKey>  $path
     * @return array<string, array{ItemKey, mixed}>
     */
    private function values(Field $itemField, mixed $items, string $class, array $path): array
    {
        $indexed = [];

        if ($items !== null && ! is_array($items)) {
            throw UnreadableValue::for($class, Change::render($path), FieldType::ValueList, $items);
        }

        foreach ($items ?? [] as $value) {
            $normalized = $this->sameness->normalize($itemField, $value, $class, Change::render($path));

            if (! is_int($normalized) && ! is_string($normalized)) {
                throw UnreadableValue::for($class, Change::render($path), $itemField->type, $value);
            }

            $key = new ItemKey([$normalized]);

            if (isset($indexed[$key->id()])) {
                throw DuplicateKey::in($class, Change::render($path), (string) $key);
            }

            $indexed[$key->id()] = [$key, $value];
        }

        return $indexed;
    }
}
