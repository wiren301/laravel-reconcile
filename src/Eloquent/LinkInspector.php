<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * Finds what still points at the other record after the planned moves.
 *
 * @phpstan-import-type Place from RelationLists
 * @phpstan-import-type ForeignKey from SchemaCache
 *
 * @internal
 */
final readonly class LinkInspector
{
    private const NAMED_TYPES = 5;

    /**
     * @param  bool  $isLocking  inside a merge, where every row a check goes by has to be locked
     */
    public function __construct(private SchemaCache $schema, private bool $isLocking = false) {}

    /**
     * @param  list<RelatedRow>  $staying
     * @param  list<RelatedRow>  $deleting
     * @param  list<string>  $taken  the fields that get the other record's value
     * @return array{conflicts: list<Conflict>, notes: list<Note>}
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $staying, array $deleting, array $taken): array
    {
        $remaining = [...$staying, ...array_filter($deleting, fn (RelatedRow $row): bool => $row->isSoftDeleted())];
        $places = array_map(fn (RelationSettings $relation): array => RelationLists::place($other, $relation->name), $settings->relations());
        $isDeleted = $settings->retirement() === Retire::Delete;
        $conflicts = $notes = [];

        foreach ($this->schema->referencing($this->schema->connectionName($other), $other->getTable()) as $link) {
            $covering = array_filter($places, fn (array $place): bool => $this->covers($place, $link, $other));
            $isIgnored = $this->isIgnored($link, $settings, $other);
            $uncovered = $isIgnored && ! $isDeleted ? null : $this->uncovered($link, $covering, $keep, $other, $taken);
            $count = $uncovered === null ? 0 : $this->count($link, $uncovered);

            if (! $isIgnored && $uncovered !== null && $count > 0) {
                $conflicts[] = $this->unknownLink($link, $count, $this->types($uncovered, $covering), $other);
            } elseif (! $isIgnored && $covering === []) {
                $notes[] = $this->emptyLink($link, $other);
            }

            if ($isDeleted && ($isIgnored || $covering !== [])) {
                $count += $this->countRemaining($link, $covering, $remaining, $keep, $other, $taken);

                if ($count > 0) {
                    $conflicts[] = $this->deleteConflict($link, $count, $other);
                }
            }
        }

        return ['conflicts' => $conflicts, 'notes' => $notes];
    }

    /**
     * Rows can point at another column than the primary key. When a merge changes the value there, the foreign key empties
     * their links, or the database refuses it. That comes before any other write, so no pick for a row's own column
     * prevents it.
     *
     * @param  list<string>  $taken  the fields that get the other record's value
     * @param  list<string>  $cleared  the fields that are cleared on the other record first
     * @return list<Conflict>
     */
    public function changedValues(Model $keep, Model $other, array $taken, array $cleared): array
    {
        $conflicts = [];

        foreach ($this->schema->referencing($this->schema->connectionName($other), $other->getTable()) as $link) {
            $conflicts[] = $this->changedValue($link, $other, $cleared, 'needs it cleared on');

            // With a cascade, rows follow their record to its new value. Following it to an empty one empties their link.
            $values = array_map(fn (string $field): mixed => StoredValue::of($other, $field), array_intersect($link['foreign_columns'], $taken));
            $isFollowed = $link['on_update'] === 'cascade' && ! in_array(null, $values, true);
            $conflicts[] = $isFollowed ? null : $this->changedValue($link, $keep, $taken, 'replaces it on');
        }

        return array_values(array_filter($conflicts));
    }

    /**
     * @param  ForeignKey  $link
     * @param  list<string>  $changed
     */
    private function changedValue(array $link, Model $record, array $changed, string $effect): ?Conflict
    {
        $fields = implode(', ', array_intersect($link['foreign_columns'], $changed));
        $rows = $fields === '' ? null : $this->pointing($link, $record);
        $count = $rows === null ? 0 : $this->count($link, $rows);

        return $count === 0 ? null : new Conflict(ConflictKind::UniqueValueReferenced, $link['table'], $link['columns'], $count, sprintf(
            'Taking %s %s %s %s, and rows in %s point at the value there through %s: %d. Pick keep for %s.',
            $fields, $effect, $record::class, ModelDescriber::keyOf($record), $link['table'], implode(', ', $link['columns']), $count, $fields,
        ));
    }

    /**
     * Whether the relation goes by this foreign key. With a morph type it only covers the rows of its own type.
     *
     * @param  Place  $place
     * @param  ForeignKey  $link
     */
    private function covers(array $place, array $link, Model $model): bool
    {
        $position = array_search($place['column'], $link['columns'], true);

        return $position !== false
            && $link['foreign_columns'][$position] === $model->getKeyName()
            && $this->isSameTable($place['table'], $link['table'], $model);
    }

    /**
     * The mark column counts as ignored: records merged earlier keep pointing where they point.
     *
     * @param  ForeignKey  $link
     */
    private function isIgnored(array $link, Reconciliation $settings, Model $model): bool
    {
        $column = $this->linkColumn($link, $model);

        if ($column === $settings->markColumn() && $this->schema->isTableOf($model, $link['table'])) {
            return true;
        }

        foreach ($settings->ignoredLinks() as $ignored) {
            if ($ignored['column'] === $column && $this->isSameTable($ignored['table'], $link['table'], $model)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The one column a foreign key goes by in ignoreLink(): the one that holds the primary key, or else
     * its first.
     *
     * @param  ForeignKey  $link
     */
    private function linkColumn(array $link, Model $model): string
    {
        $position = array_search($model->getKeyName(), $link['foreign_columns'], true);

        return $link['columns'][$position === false ? 0 : $position];
    }

    /**
     * The rows behind a foreign key that no relation covers, or null when there can't be any.
     *
     * @param  ForeignKey  $link
     * @param  array<string, Place>  $covering
     * @param  list<string>  $taken
     */
    private function uncovered(array $link, array $covering, Model $keep, Model $other, array $taken): ?Builder
    {
        $query = in_array(null, array_column($covering, 'type'), true) ? null : $this->pointing($link, $other);

        if ($query !== null && $this->schema->isTableOf($other, $link['table'])) {
            foreach ($this->notCounted($link, $keep, $other, $taken) as $record) {
                $query->where($record->getKeyName(), '!=', ModelDescriber::keyOf($record));
            }
        }

        foreach ($covering as $place) {
            $query?->where(fn (Builder $type): Builder => $type->whereNull((string) $place['type'])->orWhere((string) $place['type'], '!=', $place['morphClass']));
        }

        return $query;
    }

    /**
     * The first few morph types among the rows, for a message.
     *
     * @param  array<string, Place>  $covering
     * @return list<string>
     */
    private function types(Builder $rows, array $covering): array
    {
        $types = [];

        foreach (array_unique(array_column($covering, 'type')) as $column) {
            $distinct = LockingRead::of(clone $rows, [(string) $column], $this->isLocking)->distinct()->orderBy((string) $column);

            foreach ($distinct->limit(self::NAMED_TYPES + 1)->pluck((string) $column) as $type) {
                $types[] = $type === null ? 'without a type' : RelatedRow::text($type);
            }
        }

        return $types;
    }

    /**
     * @param  ForeignKey  $link
     */
    private function count(array $link, Builder $rows): int
    {
        return LockingRead::of($rows, $link['columns'], $this->isLocking)->count();
    }

    /**
     * The rows that point at the record through a foreign key, or null when the record holds nothing to point at.
     *
     * @param  ForeignKey  $link
     */
    private function pointing(array $link, Model $record): ?Builder
    {
        $query = $this->schema->rows($this->schema->connectionName($record), $link['table']);

        foreach ($link['columns'] as $position => $column) {
            $value = StoredValue::of($record, $link['foreign_columns'][$position]);

            // where(column, null) would become "is null", and a foreign key with a null in it points at nothing.
            if ($value === null) {
                return null;
            }

            $query->where($column, '=', StoredValue::exact($value));
        }

        return $query;
    }

    /**
     * @param  ForeignKey  $link
     * @param  array<string, Place>  $covering
     * @param  list<RelatedRow>  $remaining  rows that stay, and rows that are only soft-deleted
     * @param  list<string>  $taken
     */
    private function countRemaining(array $link, array $covering, array $remaining, Model $keep, Model $other, array $taken): int
    {
        $notCounted = $this->schema->isTableOf($other, $link['table'])
            ? array_map(fn (Model $record): string => (string) ModelDescriber::keyOf($record), $this->notCounted($link, $keep, $other, $taken))
            : [];
        $keys = [];

        // By key, because two relations can hold the same rows. In a pivot the rows of two types can have the same one.
        foreach ($remaining as $row) {
            $place = $covering[$row->relation] ?? null;

            if ($place !== null && ! in_array($row->storedKey(), $notCounted, true)) {
                $keys[implode("\0", [$place['rowKey'], $place['isPivot'] ? $place['morphClass'] : '', $row->storedKey()])] = true;
            }
        }

        return count($keys);
    }

    /**
     * The rows of the model's own table that don't stay behind: the other record goes itself, and the kept record no
     * longer points at it once a pick gives its column another value.
     *
     * @param  ForeignKey  $link
     * @param  list<string>  $taken
     * @return list<Model>
     */
    private function notCounted(array $link, Model $keep, Model $other, array $taken): array
    {
        return array_intersect($link['columns'], $taken) === [] ? [$other] : [$other, $keep];
    }

    /**
     * @param  ForeignKey  $link
     * @param  list<string>  $types  when relations cover the rows of other types
     */
    private function unknownLink(array $link, int $count, array $types, Model $other): Conflict
    {
        $ofTypes = $types === [] ? '' : sprintf(' (%s%s)', implode(', ', array_slice($types, 0, self::NAMED_TYPES)), count($types) > self::NAMED_TYPES ? ' and more' : '');

        return new Conflict(ConflictKind::UnknownLink, $link['table'], $link['columns'], $count, sprintf(
            "Rows in %s that point at %s %s through %s: %d%s. No named relation covers them. Name the relation, or leave them with ignoreLink('%s', '%s').",
            $link['table'], $other::class, ModelDescriber::keyOf($other), implode(', ', $link['columns']), $count, $ofTypes, $link['table'], $this->linkColumn($link, $other),
        ));
    }

    /**
     * @param  ForeignKey  $link
     */
    private function emptyLink(array $link, Model $other): Note
    {
        return new Note(NoteKind::EmptyLink, $link['table'], $link['columns'], 0, sprintf(
            "No rows in %s point at %s %s through %s. For a record that has them, name the relation, or leave them with ignoreLink('%s', '%s').",
            $link['table'], $other::class, ModelDescriber::keyOf($other), implode(', ', $link['columns']), $link['table'], $this->linkColumn($link, $other),
        ));
    }

    /**
     * @param  ForeignKey  $link
     */
    private function deleteConflict(array $link, int $count, Model $other): Conflict
    {
        [$kind, $effect] = match ($link['on_delete']) {
            'cascade' => [ConflictKind::DeleteCascades, 'deletes them too'],
            'set null' => [ConflictKind::DeleteNullifies, 'empties that column on them'],
            default => [ConflictKind::DeleteBlocked, sprintf('is not possible (on delete %s)', $link['on_delete'])],
        };

        return new Conflict($kind, $link['table'], $link['columns'], $count, sprintf(
            'Rows in %s, soft-deleted ones included, that still point at %s %s through %s: %d. Deleting it %s.',
            $link['table'], $other::class, ModelDescriber::keyOf($other), implode(', ', $link['columns']), $count, $effect,
        ));
    }

    private function isSameTable(string $a, string $b, Model $model): bool
    {
        return $this->schema->isSameTable($this->schema->connectionName($model), $a, $b);
    }
}
