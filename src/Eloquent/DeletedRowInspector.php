<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Finds the rows that point at a related row the merge deletes, or do once they have moved: the foreign key deletes them
 * too, empties their link or refuses the delete. Rows that the merge deletes itself don't count when they can go first,
 * and this gives that order as well. A soft delete triggers no foreign key.
 *
 * @phpstan-import-type Place from RelationLists
 * @phpstan-import-type ForeignKey from SchemaCache
 *
 * @phpstan-type Holder array{relation: string, place: Place, deleted: array<array-key, RelatedRow>, leaving: array<array-key, RelatedRow>}
 * @phpstan-type Found array{relation: string, link: ForeignKey, counts: array<array-key, int>, isAfterMove: bool, inside: list<array{relation: string, key: string, parent: string}>}
 *
 * @internal
 */
final readonly class DeletedRowInspector
{
    private const BATCH = 500;

    private const NAMED_ROWS = 5;

    /**
     * @param  bool  $isLocking  inside a merge, where every row a check goes by has to be locked
     */
    public function __construct(private SchemaCache $schema, private bool $isLocking = false) {}

    /**
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $deleting
     * @param  list<string>  $taken  the fields that get the other record's value
     * @param  list<string>  $cleared  the fields that are cleared on the other record first
     * @return list<Conflict>
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $moving, array $deleting, array $taken, array $cleared): array
    {
        $conflicts = $this->sharedKeys($other, $deleting);
        // Deleting one of the two records as a related row is a conflict of its own, with the same way out.
        $deleting = array_values(array_filter($deleting, fn (RelatedRow $row): bool => ! $this->isRecord($row, $keep, $other)));
        $found = $this->find($keep, $other, $settings, $moving, $deleting);
        $circular = $this->sort($deleting, $found)['circular'];
        $rows = $this->byRelation($deleting);

        foreach ($found as ['relation' => $relation, 'link' => $link, 'counts' => $counts, 'isAfterMove' => $isAfterMove, 'inside' => $inside]) {
            $parents = array_column(array_filter($inside, fn (array $row): bool => isset($circular[$row['relation']][$row['key']])), 'parent');

            foreach ([...$parents, ...$this->parentsOfRecords($relation, $link, $keep, $other, $settings, $taken, $cleared, $rows[$relation])] as $parent) {
                $counts[$parent] = ($counts[$parent] ?? 0) + 1;
            }

            if ($counts !== []) {
                $conflicts[] = $this->conflict($relation, $link, array_sum($counts), $isAfterMove, array_values(array_intersect_key($rows[$relation], $counts)), $other);
            }
        }

        return $conflicts;
    }

    /**
     * Other rows with the key of a deleted one. A model is deleted by its key alone, so they would go along.
     *
     * @param  list<RelatedRow>  $deleting
     * @return list<Conflict>
     */
    private function sharedKeys(Model $other, array $deleting): array
    {
        $conflicts = [];

        foreach ($this->byRelation($deleting) as $relation => $rows) {
            $place = RelationLists::place($other, $relation);
            $found = [];

            foreach ($place['isPivot'] ? [] : array_chunk(array_map(strval(...), array_keys($rows)), self::BATCH) as $keys) {
                $query = $this->schema->rows($this->schema->connectionName($other), $place['table'])->whereIn($place['rowKey'], $keys);

                foreach (($this->isLocking ? $query->lockForUpdate() : $query)->pluck($place['rowKey']) as $key) {
                    $found[] = RelatedRow::text($key);
                }
            }

            if (count($found) > count($rows)) {
                // None is found twice when the database takes two spellings for the same key.
                $shared = array_intersect_key($rows, array_filter(array_count_values($found), fn (int $count): bool => $count > 1)) ?: $rows;
                $conflicts[] = new Conflict(ConflictKind::DeleteTakesOthers, $place['table'], [$place['rowKey']], count($found) - count($rows), sprintf(
                    'Deleting paired rows of the relation %s of %s %s (%s) also deletes other rows in %s, soft-deleted ones included, because the key of their model, %s, is not unique: %d. Pick leave for those rows of %s, or give the model a key that is unique.',
                    $relation, $other::class, ModelDescriber::keyOf($other), $this->names($shared), $place['table'], $place['rowKey'], count($found) - count($rows), $relation,
                ));
            }
        }

        return $conflicts;
    }

    private function isRecord(RelatedRow $row, Model $keep, Model $other): bool
    {
        $place = RelationLists::place($other, $row->relation);

        return ! $place['isPivot'] && $this->schema->isTableOf($other, $place['table'])
            && in_array($row->storedKey(), [(string) ModelDescriber::keyOf($keep), (string) ModelDescriber::keyOf($other)], true);
    }

    /**
     * The stored keys of the rows to delete, per relation, in steps: a row goes before the one it points at.
     *
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $deleting
     * @return list<array<string, list<string>>>
     */
    public function steps(Model $keep, Model $other, Reconciliation $settings, array $moving, array $deleting): array
    {
        return $this->sort($deleting, $this->find($keep, $other, $settings, $moving, $deleting))['steps'];
    }

    /**
     * What points at the deleted rows, per relation and foreign key, apart from the two records themselves.
     *
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $deleting
     * @return list<Found>
     */
    private function find(Model $keep, Model $other, Reconciliation $settings, array $moving, array $deleting): array
    {
        $connection = $this->schema->connectionName($other);
        $deleted = $this->deleted($deleting);
        $moved = $this->byRelation($moving);
        $places = $deleted === [] ? [] : array_map(fn (RelationSettings $relation): array => RelationLists::place($other, $relation->name), $settings->relations());
        $found = [];

        foreach ($deleted as $relation => $rows) {
            foreach ($this->schema->referencing($connection, $places[$relation]['table']) as $link) {
                $holders = [];

                foreach ($places as $name => $place) {
                    // A row that moves by a column of the foreign key points at another row from then on.
                    $leaving = in_array($place['column'], $link['columns'], true) ? $moved[$name] ?? [] : [];

                    if ([...$leaving, ...$deleted[$name] ?? []] !== [] && $this->schema->isSameTable($connection, $place['table'], $link['table'])) {
                        $holders[] = ['relation' => $name, 'place' => $place, 'deleted' => $deleted[$name] ?? [], 'leaving' => $leaving];
                    }
                }

                $found[] = ['relation' => $relation, 'link' => $link, ...$this->pointing($relation, $link, $places[$relation], $rows, $holders, $keep, $other)];
            }
        }

        return $found;
    }

    /**
     * @param  ForeignKey  $link
     * @param  Place  $place
     * @param  array<array-key, RelatedRow>  $rows  the deleted ones
     * @param  list<Holder>  $holders  the relations that hold rows of the table that points
     * @return array{counts: array<array-key, int>, isAfterMove: bool, inside: list<array{relation: string, key: string, parent: string}>}
     */
    private function pointing(string $relation, array $link, array $place, array $rows, array $holders, Model $keep, Model $other): array
    {
        $counts = $inside = [];
        $isAfterMove = false;

        foreach ($this->movedColumns($link, $holders) as $moved) {
            foreach (array_chunk(array_map(strval(...), array_keys($rows)), self::BATCH) as $keys) {
                $query = $this->rowsPointingAt($link, $place, $keys, $holders, $moved, $keep, $other);

                foreach (($this->isLocking ? $query->lockForUpdate() : $query)->cursor() as $row) {
                    $row = array_map(RelatedRow::text(...), get_object_vars($row));
                    $parent = $row['reconcile_key'];
                    $held = array_filter($holders, fn (array $holder, int $position): bool => $row["reconcile_column_{$position}"] === (string) ModelDescriber::keyOf($other)
                        && ($holder['place']['type'] === null || $row["reconcile_type_{$position}"] === $holder['place']['morphClass']), ARRAY_FILTER_USE_BOTH);
                    $child = null;
                    $leaving = [];

                    foreach ($held as $position => $holder) {
                        $key = $row["reconcile_row_{$position}"];
                        $child ??= isset($holder['deleted'][$key]) ? ['relation' => $holder['relation'], 'key' => $key, 'parent' => $parent] : null;

                        if (isset($holder['leaving'][$key])) {
                            $leaving[] = $holder['place']['column'];
                        }
                    }

                    if ($child === null && array_values(array_intersect($link['columns'], $leaving)) === $moved) {
                        $counts[$parent] = ($counts[$parent] ?? 0) + 1;
                        $isAfterMove = $isAfterMove || $moved !== [];
                    } elseif ($child !== null && $moved === [] && $link['on_delete'] !== 'set null' && [$child['relation'], $child['key']] !== [$relation, $parent]) {
                        // The link of a row that goes as well may be emptied. A row that points at itself doesn't count, like the
                        // retired record itself: only MySQL refuses to delete one, and only when the foreign key restricts.
                        $inside[] = $child;
                    }
                }
            }
        }

        return ['counts' => $counts, 'isAfterMove' => $isAfterMove, 'inside' => $inside];
    }

    /**
     * Which columns of the foreign key can get the kept record's key together when a row moves, first of all none. A row
     * can move by more than one when two relations hold it.
     *
     * @param  ForeignKey  $link
     * @param  list<Holder>  $holders
     * @return list<list<string>>
     */
    private function movedColumns(array $link, array $holders): array
    {
        $leaving = array_filter($holders, fn (array $holder): bool => $holder['leaving'] !== []);
        $sets = [[]];

        foreach (array_intersect($link['columns'], array_map(fn (array $holder): string => $holder['place']['column'], $leaving)) as $column) {
            foreach ($sets as $set) {
                $sets[] = [...$set, $column];
            }
        }

        return $sets;
    }

    /**
     * The rows that point at some of the deleted ones once these columns have the kept record's key, each with the key of
     * that one, and with what tells which relations of the other record hold it. The two records themselves are left out:
     * theirs can be another value by then.
     *
     * @param  ForeignKey  $link
     * @param  Place  $place
     * @param  list<string>  $keys
     * @param  list<Holder>  $holders
     * @param  list<string>  $moved
     */
    private function rowsPointingAt(array $link, array $place, array $keys, array $holders, array $moved, Model $keep, Model $other): Builder
    {
        $parents = $this->rows($place, $keys, $other)->select([$place['rowKey'].' as reconcile_key']);

        foreach ($link['foreign_columns'] as $position => $column) {
            $parents->addSelect(new ExactColumn($column, "reconcile_{$position}"));
        }

        $query = $this->schema->rows($this->schema->connectionName($other), $link['table'])->select(['reconcile_key'])
            ->joinSub($this->isLocking ? $parents->lockForUpdate() : $parents, 'reconcile_parents', function (JoinClause $join) use ($link, $moved, $keep): void {
                foreach ($link['columns'] as $position => $column) {
                    in_array($column, $moved, true)
                        ? $join->where("reconcile_{$position}", '=', ModelDescriber::keyOf($keep))
                        : $join->on(new ExactColumn($column), '=', "reconcile_{$position}");
                }
            });

        foreach ($moved as $column) {
            $query->where(new ExactColumn($column), '=', ModelDescriber::keyOf($other));
        }

        foreach ($holders as $position => ['place' => $holder]) {
            $query->addSelect(["{$holder['rowKey']} as reconcile_row_{$position}", "{$holder['column']} as reconcile_column_{$position}"]);
            $holder['type'] === null ? null : $query->addSelect("{$holder['type']} as reconcile_type_{$position}");
        }

        return $this->schema->isTableOf($other, $link['table'])
            ? $query->whereNotIn($other->getKeyName(), [ModelDescriber::keyOf($keep), ModelDescriber::keyOf($other)])
            : $query;
    }

    /**
     * The deleted rows that the two records themselves point at, with the values they have by then.
     *
     * @param  ForeignKey  $link
     * @param  list<string>  $taken
     * @param  list<string>  $cleared
     * @param  array<array-key, RelatedRow>  $rows
     * @return list<string>
     */
    private function parentsOfRecords(string $relation, array $link, Model $keep, Model $other, Reconciliation $settings, array $taken, array $cleared, array $rows): array
    {
        if (! $this->schema->isTableOf($other, $link['table'])) {
            return [];
        }

        $parents = [];
        $records = [array_map(fn (string $column): mixed => StoredValue::of(in_array($column, $taken, true) ? $other : $keep, $column), $link['columns'])];

        // Its own delete comes after the one of its rows, so only an emptied link doesn't matter by then.
        if ($settings->retirement() !== Retire::Delete || $link['on_delete'] !== 'set null') {
            $records[] = array_map(fn (string $column): mixed => in_array($column, $cleared, true) ? null : StoredValue::of($other, $column), $link['columns']);
        }

        foreach ($records as $values) {
            foreach (in_array(null, $values, true) ? [] : array_chunk(array_map(strval(...), array_keys($rows)), self::BATCH) as $keys) {
                $place = RelationLists::place($other, $relation);
                $query = $this->rows($place, $keys, $other);

                foreach ($values as $position => $value) {
                    $query->where(new ExactColumn($link['foreign_columns'][$position]), '=', StoredValue::exact($value));
                }

                foreach (($this->isLocking ? $query->lockForUpdate() : $query)->pluck($place['rowKey']) as $key) {
                    $parents[] = RelatedRow::text($key);
                }
            }
        }

        return $parents;
    }

    /**
     * Rows of a relation of the other record.
     *
     * @param  Place  $place
     * @param  list<string>  $keys
     */
    private function rows(array $place, array $keys, Model $other): Builder
    {
        $query = $this->schema->rows($this->schema->connectionName($other), $place['table'])
            ->where($place['column'], '=', ModelDescriber::keyOf($other))
            ->whereIn($place['rowKey'], $keys);

        return $place['type'] === null ? $query : $query->where($place['type'], '=', $place['morphClass']);
    }

    /**
     * Puts rows before the ones they point at. What is left at the end points at each other in a circle.
     *
     * @param  list<RelatedRow>  $deleting
     * @param  list<Found>  $found
     * @return array{steps: list<array<string, list<string>>>, circular: array<string, array<array-key, RelatedRow>>}
     */
    private function sort(array $deleting, array $found): array
    {
        $left = $this->byRelation($deleting);
        $steps = [];

        do {
            $pointedAt = $step = [];

            foreach ($found as ['relation' => $relation, 'inside' => $inside]) {
                foreach ($inside as $row) {
                    if (isset($left[$row['relation']][$row['key']])) {
                        $pointedAt[$relation][$row['parent']] = true;
                    }
                }
            }

            foreach ($left as $relation => $rows) {
                $free = array_diff_key($rows, $pointedAt[$relation] ?? []);
                $left[$relation] = array_diff_key($rows, $free);

                if ($free !== []) {
                    $step[$relation] = array_map(strval(...), array_keys($free));
                }
            }

            if ($step !== []) {
                $steps[] = $step;
            }
        } while ($step !== []);

        return ['steps' => $steps, 'circular' => $left];
    }

    /**
     * The rows that are really gone once the merge deleted them.
     *
     * @param  list<RelatedRow>  $deleting
     * @return array<string, array<array-key, RelatedRow>>
     */
    private function deleted(array $deleting): array
    {
        return $this->byRelation(array_values(array_filter($deleting, fn (RelatedRow $row): bool => ! $row->isSoftDeleted())));
    }

    /**
     * @param  list<RelatedRow>  $rows
     * @return array<string, array<array-key, RelatedRow>> by stored key
     */
    private function byRelation(array $rows): array
    {
        $byRelation = [];

        foreach ($rows as $row) {
            $byRelation[$row->relation][$row->storedKey()] = $row;
        }

        return $byRelation;
    }

    /**
     * @param  ForeignKey  $link
     * @param  list<RelatedRow>  $rows
     */
    private function conflict(string $relation, array $link, int $count, bool $isAfterMove, array $rows, Model $other): Conflict
    {
        $columns = implode(', ', $link['columns']);
        [$kind, $effect] = match ($link['on_delete']) {
            'cascade' => [ConflictKind::DeleteCascades, 'also deletes'],
            'set null' => [ConflictKind::DeleteNullifies, sprintf('also empties %s on', $columns)],
            default => [ConflictKind::DeleteBlocked, sprintf('is not possible (on delete %s) because of', $link['on_delete'])],
        };

        return new Conflict($kind, $link['table'], $link['columns'], $count, sprintf(
            'Deleting paired rows of the relation %s of %s %s (%s) %s rows in %s, soft-deleted ones included, that point at them%s through %s: %d. Pick leave for those rows of %s, or let the rows in %s point at something else first.',
            $relation, $other::class, ModelDescriber::keyOf($other), $this->names($rows),
            $effect, $link['table'], $isAfterMove ? ' (some only once the merge has moved them)' : '', $columns, $count, $relation, $link['table'],
        ));
    }

    /**
     * @param  array<array-key, RelatedRow>  $rows
     */
    private function names(array $rows): string
    {
        $names = array_map(fn (RelatedRow $row): string => $row->name(), array_slice($rows, 0, self::NAMED_ROWS));

        return implode(', ', $names).(count($rows) > self::NAMED_ROWS ? ' and more' : '');
    }
}
