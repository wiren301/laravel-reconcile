<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds what still points at the other record after the planned moves, and what would point at itself.
 *
 * @phpstan-import-type Place from RelationLists
 *
 * @phpstan-type ForeignKey array{table: string, columns: list<string>, foreign_columns: list<string>, on_delete: string}
 */
final readonly class LinkInspector
{
    public function __construct(private SchemaCache $schema) {}

    /**
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $staying
     * @param  list<RelatedRow>  $deleting
     * @param  list<string>  $taken  the fields that get the other record's value
     * @return array{conflicts: list<Conflict>, notes: list<Note>}
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $moving, array $staying, array $deleting, array $taken): array
    {
        $remaining = [...$staying, ...array_filter($deleting, fn (RelatedRow $row): bool => $row->isSoftDeleted())];
        $places = array_map(fn (RelationSettings $relation): array => RelationLists::place($other, $relation->name), $settings->relations());
        $isDeleted = $settings->retirement() === Retire::Delete;
        $conflicts = $notes = $selfLinks = [];

        foreach ($this->schema->referencing($this->schema->connectionName($other), $other->getTable()) as $link) {
            $relations = array_keys(array_filter($places, fn (array $place): bool => $this->covers($place, $link, $other)));
            $isAccepted = $relations !== [] || $this->isIgnored($link, $settings, $other);

            if (! $isAccepted) {
                $count = $this->countPointing($link, $keep, $other, $taken);

                if ($count > 0) {
                    $conflicts[] = $this->unknownLink($link, $count, $other);
                } else {
                    $notes[] = new Note($link['table'], $this->linkColumn($link, $other));
                }
            } elseif ($isDeleted) {
                $count = $relations === []
                    ? $this->countPointing($link, $keep, $other, $taken)
                    : $this->countRemaining($link, $relations, $remaining, $keep, $other, $taken);

                if ($count > 0) {
                    $conflicts[] = $this->deleteConflict($link, $count, $other);
                }
            }

            if ($this->isOwnTable($link['table'], $other) && ($selfLink = $this->pickedSelfLink($link, $keep, $other, $taken)) !== null) {
                $selfLinks[] = $selfLink;
            }
        }

        return [
            'conflicts' => [...$conflicts, ...$selfLinks, ...$this->movedSelfLinks($places, $moving, $keep, $other), ...$this->deletedRecords($places, $deleting, $keep, $other)],
            'notes' => $notes,
        ];
    }

    /**
     * @param  Place  $place
     * @param  ForeignKey  $link
     */
    private function covers(array $place, array $link, Model $model): bool
    {
        $position = array_search($place['column'], $link['columns'], true);

        return $position !== false
            && $link['foreign_columns'][$position] === $model->getKeyName()
            && $this->schema->isSameConnection($model, $place['related'])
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

        if ($column === $settings->markColumn() && $this->isOwnTable($link['table'], $model)) {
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
     * The one column a foreign key goes by in a note and in ignoreLink(): the one that holds the primary key, or else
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
     * @param  ForeignKey  $link
     * @param  list<string>  $taken
     */
    private function countPointing(array $link, Model $keep, Model $other, array $taken): int
    {
        $query = $other->getConnection()->table($link['table'])->useWritePdo();

        foreach ($link['columns'] as $position => $column) {
            $value = $other->getRawOriginal($link['foreign_columns'][$position]);

            // where(column, null) would become "is null", and a foreign key with a null in it points at nothing.
            if ($value === null) {
                return 0;
            }

            $query->where($column, '=', $value);
        }

        if ($this->isOwnTable($link['table'], $other)) {
            foreach ($this->notCounted($link, $keep, $other, $taken) as $record) {
                $query->where($record->getKeyName(), '!=', ModelDescriber::keyOf($record));
            }
        }

        return $query->count();
    }

    /**
     * @param  ForeignKey  $link
     * @param  list<string>  $relations  the relations that cover the link
     * @param  list<RelatedRow>  $remaining  rows that stay, and rows that are only soft-deleted
     * @param  list<string>  $taken
     */
    private function countRemaining(array $link, array $relations, array $remaining, Model $keep, Model $other, array $taken): int
    {
        $notCounted = $this->isOwnTable($link['table'], $other)
            ? array_map(fn (Model $record): string => (string) ModelDescriber::keyOf($record), $this->notCounted($link, $keep, $other, $taken))
            : [];
        $keys = [];

        // By key, because two relations can hold the same rows.
        foreach ($remaining as $row) {
            if (in_array($row->relation, $relations, true) && ! in_array($row->storedKey(), $notCounted, true)) {
                $keys[$row->storedKey()] = true;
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
     * @param  list<string>  $taken
     */
    private function pickedSelfLink(array $link, Model $keep, Model $other, array $taken): ?Conflict
    {
        $picked = array_values(array_intersect($link['columns'], $taken));

        if ($picked === []) {
            return null;
        }

        $keepKey = ModelDescriber::keyOf($keep);
        $query = $keep->newModelQuery()->toBase()->useWritePdo()->whereIn($keep->getKeyName(), [$keepKey, ModelDescriber::keyOf($other)]);

        foreach ($link['columns'] as $position => $column) {
            $value = (in_array($column, $taken, true) ? $other : $keep)->getRawOriginal($column);

            if ($value === null) {
                return null;
            }

            $query->where($link['foreign_columns'][$position], '=', $value);
        }

        $target = $query->value($keep->getKeyName());

        return $target === null ? null : new Conflict(ConflictKind::SelfLink, $link['table'], $link['columns'], 1, sprintf(
            'Taking %s would make %s %s point at %s. Pick keep there.',
            implode(', ', $picked), $keep::class, $keepKey, $target === $keepKey ? 'itself' : 'the record being retired',
        ));
    }

    /**
     * @param  array<string, Place>  $places
     * @param  list<RelatedRow>  $moving
     * @return list<Conflict>
     */
    private function movedSelfLinks(array $places, array $moving, Model $keep, Model $other): array
    {
        $conflicts = [];

        foreach ($moving as $row) {
            $place = $places[$row->relation];

            if (! $this->isToOwnTable($place, $keep)) {
                continue;
            }

            $target = match ($row->storedKey()) {
                RelatedRow::text($keep->getRawOriginal($place['relatedKey'])) => 'itself',
                // Only a pivot row makes the kept record point at the retired one; in a child table it is the other way round.
                $place['isPivot'] ? RelatedRow::text($other->getRawOriginal($place['relatedKey'])) : null => 'the record being retired',
                default => null,
            };

            if ($target !== null) {
                $conflicts[] = new Conflict(ConflictKind::SelfLink, $place['table'], [$place['column']], 1, sprintf(
                    'Moving %s would make %s %s point at %s. Let that row stay.', $row->path, $keep::class, ModelDescriber::keyOf($keep), $target,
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
            $place = $places[$row->relation];

            if ($place['isPivot'] || ! $this->isToOwnTable($place, $keep)) {
                continue;
            }

            foreach (['the kept record' => $keep, 'the record being retired' => $other] as $role => $record) {
                if ($row->storedKey() === (string) ModelDescriber::keyOf($record)) {
                    $conflicts[] = new Conflict(ConflictKind::SelfLink, $place['table'], [$place['column']], 1, sprintf(
                        'Deleting %s would delete %s %s, %s. Pick leave there.', $row->path, $record::class, ModelDescriber::keyOf($record), $role,
                    ));
                }
            }
        }

        return $conflicts;
    }

    /**
     * @param  ForeignKey  $link
     */
    private function unknownLink(array $link, int $count, Model $other): Conflict
    {
        return new Conflict(ConflictKind::UnknownLink, $link['table'], $link['columns'], $count, sprintf(
            "Rows in %s that point at %s %s through %s: %d. No named relation covers them. Name the relation, or leave them with ignoreLink('%s', '%s').",
            $link['table'], $other::class, ModelDescriber::keyOf($other), implode(', ', $link['columns']), $count, $link['table'], $this->linkColumn($link, $other),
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

    /**
     * @param  Place  $place
     */
    private function isToOwnTable(array $place, Model $model): bool
    {
        return $this->schema->isSameConnection($model, $place['related']) && $this->isOwnTable($place['related']->getTable(), $model);
    }

    private function isOwnTable(string $table, Model $model): bool
    {
        return $this->isSameTable($table, $model->getTable(), $model);
    }

    private function isSameTable(string $a, string $b, Model $model): bool
    {
        return $this->schema->isSameTable($this->schema->connectionName($model), $a, $b);
    }
}
