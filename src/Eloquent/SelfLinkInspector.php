<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds what would make the kept record point at itself or at the retired one, and what would delete either of them as
 * a related row.
 *
 * @phpstan-import-type Place from RelationLists
 * @phpstan-import-type ForeignKey from SchemaCache
 *
 * @internal
 */
final readonly class SelfLinkInspector
{
    private const KEPT = 'itself';

    private const RETIRED = 'the record being retired';

    /**
     * @param  bool  $isLocking  inside a merge, where every row a check goes by has to be locked
     */
    public function __construct(private SchemaCache $schema, private bool $isLocking = false) {}

    /**
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $deleting
     * @param  list<string>  $taken  the fields that get the other record's value
     * @return list<Conflict>
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $moving, array $deleting, array $taken): array
    {
        $places = array_filter(
            array_map(fn (RelationSettings $relation): array => RelationLists::place($other, $relation->name), $settings->relations()),
            fn (array $place): bool => $this->schema->isTableOf($keep, $place['related']->getTable()),
        );

        return [
            ...$this->pickedFields($places, $keep, $other, $taken),
            ...$this->movedRows($places, $moving, $keep, $other),
            ...$this->deletedRecords($places, $deleting, $keep, $other),
        ];
    }

    /**
     * @param  array<string, Place>  $places
     * @param  list<string>  $taken
     * @return list<Conflict>
     */
    private function pickedFields(array $places, Model $keep, Model $other, array $taken): array
    {
        $conflicts = $reported = [];

        foreach ($this->schema->referencing($this->schema->connectionName($keep), $keep->getTable()) as $link) {
            $picked = array_values(array_intersect($link['columns'], $taken));

            if ($picked !== [] && $this->schema->isTableOf($keep, $link['table']) && ($target = $this->targetOfKey($link, $keep, $other, $taken)) !== null) {
                $conflicts[] = $this->pickedField($link['table'], $link['columns'], $picked, $keep, $target);
                $reported = [...$reported, ...$link['columns']];
            }
        }

        foreach ($places as $place) {
            $column = $place['column'];

            if (! $place['isPivot'] && in_array($column, array_diff($taken, $reported), true) && ($target = $this->targetOfRelation($place, $keep, $other, $taken)) !== null) {
                $conflicts[] = $this->pickedField($place['table'], [$column], [$column], $keep, $target);
                $reported[] = $column;
            }
        }

        return $conflicts;
    }

    /**
     * @param  ForeignKey  $link
     * @param  list<string>  $taken
     */
    private function targetOfKey(array $link, Model $keep, Model $other, array $taken): ?string
    {
        $keepKey = ModelDescriber::keyOf($keep);
        $query = $keep->newModelQuery()->toBase()->useWritePdo()->whereIn($keep->getKeyName(), [$keepKey, ModelDescriber::keyOf($other)]);

        foreach ($link['columns'] as $position => $column) {
            $value = StoredValue::of(in_array($column, $taken, true) ? $other : $keep, $column);

            if ($value === null) {
                return null;
            }

            $query->where($link['foreign_columns'][$position], '=', StoredValue::exact($value));
        }

        $target = ($this->isLocking ? $query->lockForUpdate() : $query)->value($keep->getKeyName());

        return match ($target) {
            null => null,
            $keepKey => self::KEPT,
            default => self::RETIRED,
        };
    }

    /**
     * Without a foreign key the column can be of another type than the key and hold anything, so it is compared the way
     * the relation does it: the column against the key.
     *
     * @param  Place  $place
     * @param  list<string>  $taken
     */
    private function targetOfRelation(array $place, Model $keep, Model $other, array $taken): ?string
    {
        if ($place['type'] !== null && ! $this->holds(in_array($place['type'], $taken, true) ? $other : $keep, $place['type'], $place['morphClass'])) {
            return null;
        }

        return match (true) {
            $this->holds($other, $place['column'], ModelDescriber::keyOf($keep)) => self::KEPT,
            $this->holds($other, $place['column'], ModelDescriber::keyOf($other)) => self::RETIRED,
            default => null,
        };
    }

    private function holds(Model $record, string $column, int|string|null $value): bool
    {
        $query = $record->newModelQuery()->toBase()->useWritePdo()
            ->where($record->getKeyName(), '=', ModelDescriber::keyOf($record))
            ->where($column, '=', $value);

        return LockingRead::of($query, [$record->getKeyName()], $this->isLocking)->exists();
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $picked
     */
    private function pickedField(string $table, array $columns, array $picked, Model $keep, string $target): Conflict
    {
        return new Conflict(ConflictKind::SelfLink, $table, $columns, 1, sprintf(
            'Taking %s would make %s %s point at %s. Pick keep there.', implode(', ', $picked), $keep::class, ModelDescriber::keyOf($keep), $target,
        ));
    }

    /**
     * @param  array<string, Place>  $places
     * @param  list<RelatedRow>  $moving
     * @return list<Conflict>
     */
    private function movedRows(array $places, array $moving, Model $keep, Model $other): array
    {
        $conflicts = [];

        foreach ($moving as $row) {
            $place = $places[$row->relation] ?? null;

            if ($place === null) {
                continue;
            }

            $target = match ($row->storedKey()) {
                RelatedRow::text(StoredValue::of($keep, $place['relatedKey'])) => self::KEPT,
                // Only a pivot row makes the kept record point at the retired one; in a child table it is the other way round.
                $place['isPivot'] ? RelatedRow::text(StoredValue::of($other, $place['relatedKey'])) : null => self::RETIRED,
                default => null,
            };

            if ($target !== null) {
                $conflicts[] = new Conflict(ConflictKind::SelfLink, $place['table'], [$place['column']], 1, sprintf(
                    'Moving %s would make %s %s point at %s. Let that row stay.', $row->name(), $keep::class, ModelDescriber::keyOf($keep), $target,
                ));
            }
        }

        return $conflicts;
    }

    /**
     * A row of a relation to the model's own table can be one of the two records. A pivot row never is one.
     *
     * @param  array<string, Place>  $places
     * @param  list<RelatedRow>  $deleting
     * @return list<Conflict>
     */
    private function deletedRecords(array $places, array $deleting, Model $keep, Model $other): array
    {
        $conflicts = [];

        foreach ($deleting as $row) {
            $place = $places[$row->relation] ?? null;

            if ($place === null || $place['isPivot']) {
                continue;
            }

            foreach (['the kept record' => $keep, self::RETIRED => $other] as $role => $record) {
                if ($row->storedKey() === (string) ModelDescriber::keyOf($record)) {
                    $conflicts[] = new Conflict(ConflictKind::SelfLink, $place['table'], [$place['column']], 1, sprintf(
                        'Deleting %s would delete %s %s, %s. Pick leave there.', $row->name(), $record::class, ModelDescriber::keyOf($record), $role,
                    ));
                }
            }
        }

        return $conflicts;
    }
}
