<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Finds the unique indexes a merge would break. The database compares the values, so its collation decides what is the
 * same, and a null never is.
 *
 * @phpstan-import-type Place from RelationLists
 *
 * @internal
 */
final readonly class UniqueInspector
{
    private const NAMED_ROWS = 5;

    /**
     * @param  bool  $isLocking  inside a merge, where every row a check goes by has to be locked
     */
    public function __construct(private SchemaCache $schema, private bool $isLocking = false) {}

    /**
     * @param  list<RelatedRow>  $moving
     * @param  list<string>  $taken  the fields that get the other record's value
     * @return array{conflicts: list<Conflict>, moves: array<string, mixed>}
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $moving, array $taken): array
    {
        [$conflicts, $moves] = $this->pickedValues($keep, $other, $settings, $taken);

        return ['conflicts' => [...$this->movingRows($keep, $other, $settings, $moving), ...$conflicts], 'moves' => $moves];
    }

    /**
     * @return list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>
     */
    private function uniqueIndexes(string $connection, string $table, Reconciliation $settings): array
    {
        // Laravel gives the names in lower case, however the index was created.
        $ignored = array_map(strtolower(...), $settings->ignoredUniques());

        return array_values(array_filter(
            $this->schema->indexes($connection, $table),
            fn (array $index): bool => $index['unique'] && ! in_array(strtolower($index['name']), $ignored, true),
        ));
    }

    /**
     * @param  list<RelatedRow>  $moving
     * @return list<Conflict>
     */
    private function movingRows(Model $keep, Model $other, Reconciliation $settings, array $moving): array
    {
        $rows = [];

        foreach ($moving as $row) {
            $rows[$row->relation][$row->storedKey()] = $row;
        }

        $places = [];

        foreach (array_keys($rows) as $relation) {
            $places[$relation] = RelationLists::place($other, $relation);
        }

        $conflicts = [];

        foreach ($places as $relation => $place) {
            foreach ($this->uniqueIndexes($this->schema->connectionName($place['related']), $place['table'], $settings) as $index) {
                if (! in_array($place['column'], $index['columns'], true)) {
                    continue;
                }

                $alike = $this->alike($place, $index['columns'], $this->movingAlong($place, $places), $keep, $other);
                // Rows that don't move are left out here: a list of keys in the query could grow without limit.
                $clashing = array_intersect_key($rows[$relation], array_flip($alike));

                if ($clashing !== []) {
                    $conflicts[] = $this->clash($place, $relation, $index, $clashing, $keep, $settings->relations()[$relation]->pairOn);
                }
            }
        }

        return $conflicts;
    }

    /**
     * The relations with moving rows in the same table, whose columns change in the same merge.
     *
     * @param  Place  $place
     * @param  array<string, Place>  $places
     * @return list<Place>
     */
    private function movingAlong(array $place, array $places): array
    {
        $connection = $this->schema->connectionName($place['related']);

        return array_values(array_filter($places, fn (array $along): bool => $this->schema->isSameTable($connection, $along['table'], $place['table'])));
    }

    /**
     * The keys of the other record's rows that equal one of the kept record's on the rest of the index.
     *
     * @param  Place  $place
     * @param  list<string>  $index
     * @param  list<Place>  $movingAlong
     * @return list<string>
     */
    private function alike(array $place, array $index, array $movingAlong, Model $keep, Model $other): array
    {
        $keys = [ModelDescriber::keyOf($keep), ModelDescriber::keyOf($other)];

        $query = $place['related']->getConnection()->table($place['table'].' as moving')->useWritePdo()
            ->where('moving.'.$place['column'], '=', $keys[1])
            ->join($place['table'].' as kept', function (JoinClause $join) use ($place, $index, $movingAlong, $keys): void {
                $join->where('kept.'.$place['column'], '=', $keys[0]);

                foreach (array_diff($index, [$place['column']]) as $column) {
                    $along = array_values(array_filter($movingAlong, fn (array $along): bool => $along['column'] === $column));

                    $join->where(function (Builder $same) use ($column, $along, $keys): void {
                        $same->whereColumn('moving.'.$column, '=', 'kept.'.$column);

                        // Both records' keys are the same key once that relation has moved its rows as well.
                        foreach ($along as $relation) {
                            $same->orWhere(function (Builder $both) use ($column, $relation, $keys): void {
                                foreach (['moving', 'kept'] as $side) {
                                    $both->whereIn($side.'.'.$column, $keys);

                                    if ($relation['type'] !== null) {
                                        $both->where($side.'.'.$relation['type'], '=', $relation['morphClass']);
                                    }
                                }
                            });
                        }
                    });
                }
            });

        if ($place['type'] !== null) {
            $query->where('moving.'.$place['type'], '=', $place['morphClass']);
        }

        // A row can come back twice with a lock, which can't go together with distinct. The caller goes by key.
        $query = $this->isLocking ? $query->lockForUpdate() : $query->distinct();

        return array_map(RelatedRow::text(...), array_values($query->pluck('moving.'.$place['rowKey'])->all()));
    }

    /**
     * @param  Place  $place
     * @param  array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}  $index
     * @param  non-empty-array<RelatedRow>  $rows
     * @param  list<string>|null  $pairOn
     */
    private function clash(array $place, string $relation, array $index, array $rows, Model $keep, ?array $pairOn): Conflict
    {
        $names = array_map(fn (RelatedRow $row): string => $row->name(), array_slice($rows, 0, self::NAMED_ROWS));
        $rest = array_values(array_diff($index['columns'], [$place['column'], $place['type']]));
        $advice = match (true) {
            $rest === [] || $place['isPivot'] => '',
            $pairOn === null || array_diff($pairOn, $rest) !== [] => sprintf(', or pair the relation on %s', implode(', ', $rest)),
            // They already pair on those columns, so that is no way out.
            ModelDescriber::deletedAtColumn($place['related']) !== null => ', or remove one of the two rows first: a live and a soft-deleted row never pair',
            default => ', or remove one of the two rows first',
        };

        return new Conflict(ConflictKind::UniqueClash, $place['table'], $index['columns'], count($rows), sprintf(
            '%s %s already has a row in %s that is the same in the unique index %s on %s, for %d of the rows that %s would move: %s%s. Leave them behind%s.',
            $keep::class, ModelDescriber::keyOf($keep), $place['table'], $index['name'], implode(', ', $index['columns']), count($rows), $relation,
            implode(', ', $names), count($rows) > self::NAMED_ROWS ? ' and more' : '',
            $advice,
        ));
    }

    /**
     * @param  list<string>  $taken
     * @return array{list<Conflict>, array<string, mixed>}
     */
    private function pickedValues(Model $keep, Model $other, Reconciliation $settings, array $taken): array
    {
        $connection = $this->schema->connectionName($keep);
        $nullable = array_column(array_filter($this->schema->columns($connection, $keep->getTable()), fn (array $column): bool => $column['nullable']), 'name');
        $conflicts = $moves = [];

        foreach ($this->uniqueIndexes($connection, $keep->getTable(), $settings) as $index) {
            $picked = array_values(array_intersect($index['columns'], $taken));

            if ($index['primary'] || $picked === []) {
                continue;
            }

            $holders = $this->holders($index['columns'], $keep, $other, $taken);

            if ($holders === null) {
                continue;
            }

            $elsewhere = LockingRead::of((clone $holders)->where($keep->getKeyName(), '!=', ModelDescriber::keyOf($other)), [$keep->getKeyName()], $this->isLocking);
            $count = $elsewhere->count();
            $clearable = array_values(array_intersect($picked, $nullable));

            if ($count > 0) {
                $conflicts[] = new Conflict(ConflictKind::UniqueValueHeldElsewhere, $keep->getTable(), $index['columns'], $count, sprintf(
                    'Taking %s would give %s %s the same values as %s %s in the unique index %s on %s.',
                    implode(', ', $picked), $keep::class, ModelDescriber::keyOf($keep), $keep::class, RelatedRow::text($elsewhere->value($keep->getKeyName())), $index['name'], implode(', ', $index['columns']),
                ));
            } elseif (LockingRead::of($holders, [$keep->getKeyName()], $this->isLocking)->exists()) {
                if ($clearable === []) {
                    $conflicts[] = new Conflict(ConflictKind::UniqueValueCannotClear, $keep->getTable(), $index['columns'], 1, sprintf(
                        'Taking %s needs it cleared on %s %s first, because of the unique index %s on %s, and it can\'t be empty there.',
                        implode(', ', $picked), $other::class, ModelDescriber::keyOf($other), $index['name'], implode(', ', $index['columns']),
                    ));
                }

                foreach ($clearable as $column) {
                    $moves[$column] = StoredValue::of($other, $column);
                }
            }
        }

        return [$conflicts, $moves];
    }

    /**
     * Every other record with the values the kept one ends up with, or null when one of them is null.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $taken
     */
    private function holders(array $columns, Model $keep, Model $other, array $taken): ?Builder
    {
        $query = $keep->newModelQuery()->toBase()->useWritePdo()->where($keep->getKeyName(), '!=', ModelDescriber::keyOf($keep));

        foreach ($columns as $column) {
            $value = StoredValue::of(in_array($column, $taken, true) ? $other : $keep, $column);

            if ($value === null) {
                return null;
            }

            $query->where(new ExactColumn($column), '=', StoredValue::exact($value));
        }

        return $query;
    }
}
