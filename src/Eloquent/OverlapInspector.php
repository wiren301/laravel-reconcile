<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds rows that two named relations hold and that can't get both of their picks. Two relations hold the same rows when
 * they go by the same link, and can share some when each goes by a column of its own in one table. By such a column the
 * kept record can hold a row of the other one too, which is lost to it when that row is deleted.
 *
 * @phpstan-import-type Place from RelationLists
 *
 * @internal
 */
final readonly class OverlapInspector
{
    private const MOVES = 'moves';

    private const STAYS = 'stays';

    private const DELETED = 'deleted';

    /**
     * @param  bool  $isLocking  inside a merge, where every row a check goes by has to be locked
     */
    public function __construct(private SchemaCache $schema, private bool $isLocking = false) {}

    /**
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $staying
     * @param  list<RelatedRow>  $deleting
     * @return list<Conflict>
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $moving, array $staying, array $deleting): array
    {
        $effects = $places = $conflicts = [];

        foreach ([self::MOVES => $moving, self::STAYS => $staying, self::DELETED => $deleting] as $effect => $rows) {
            foreach ($rows as $row) {
                $effects[$row->relation][$row->storedKey()] = $effect;
            }
        }

        foreach (array_keys(array_intersect_key($settings->relations(), $effects)) as $relation) {
            $place = RelationLists::place($other, $relation);

            foreach ($places as $earlier => $earlierPlace) {
                $count = $this->countDisagreeing($earlierPlace, $effects[$earlier], $place, $effects[$relation], $other);

                if ($count > 0) {
                    $conflicts[] = $this->conflict($earlier, $earlierPlace, $relation, $place, $count, $other);
                }
            }

            $places[$relation] = $place;
        }

        foreach ($places as $relation => $place) {
            $deleted = array_filter($effects[$relation], fn (string $effect): bool => $effect === self::DELETED);

            foreach (array_keys($settings->relations()) as $through) {
                $keptPlace = RelationLists::place($keep, $through);
                $count = $this->countKept($place, $deleted, $other, $keptPlace, $keep);

                if ($count > 0) {
                    $conflicts[] = new Conflict(ConflictKind::RelationsDisagree, $place['table'], [$place['column'], $keptPlace['column']], $count, sprintf(
                        'Rows of %s %s in %s would be deleted through %s, and %s %s holds them through %s: %d. Pick leave for them in %s.',
                        $other::class, ModelDescriber::keyOf($other), $place['table'], $relation, $keep::class, ModelDescriber::keyOf($keep), $through, $count, $relation,
                    ));
                }
            }
        }

        return $conflicts;
    }

    /**
     * Whether two relations point at the record by the same columns and for the same type, and so hold the same rows.
     *
     * @param  Place  $a
     * @param  Place  $b
     */
    public function isSameLink(array $a, array $b, Model $record): bool
    {
        return $a['column'] === $b['column'] && $a['type'] === $b['type'] && $a['morphClass'] === $b['morphClass'] && $this->isSameTable($a, $b, $record);
    }

    /**
     * Whether a key means the same row in both relations. A pivot row is told apart by the record's own key as well.
     *
     * @param  Place  $a
     * @param  Place  $b
     */
    public function isSameRow(array $a, array $b, Model $record): bool
    {
        return $a['rowKey'] === $b['rowKey'] && $a['isPivot'] === $b['isPivot']
            && ($a['isPivot'] ? $this->isSameLink($a, $b, $record) : $this->isSameTable($a, $b, $record));
    }

    /**
     * @param  Place  $a
     * @param  non-empty-array<array-key, self::*>  $effectsA  by stored key
     * @param  Place  $b
     * @param  non-empty-array<array-key, self::*>  $effectsB
     */
    private function countDisagreeing(array $a, array $effectsA, array $b, array $effectsB, Model $record): int
    {
        // Without their keys, because a spread lets a string key of the one overwrite the same key of the other.
        $effects = array_unique([...array_values($effectsA), ...array_values($effectsB)]);

        if (! $this->isSameTable($a, $b, $record) || $effects === [self::MOVES]) {
            return 0;
        }

        // The same rows under other keys can't be matched.
        if ($this->isSameLink($a, $b, $record) && ! $this->isSameRow($a, $b, $record)) {
            return count($effectsA);
        }

        // By a column of its own each, a row can move by one and stay by the other, but not be deleted by one of them.
        $isSameColumn = $a['column'] === $b['column'];

        if (! $isSameColumn && ! in_array(self::DELETED, $effects, true)) {
            return 0;
        }

        $count = 0;

        foreach ($this->sharedKeys($a, $effectsA, $b, $effectsB, $record) as [$keyA, $keyB]) {
            $pair = [$effectsA[$keyA] ?? null, $effectsB[$keyB] ?? null];

            if (! in_array(null, $pair, true) && $pair[0] !== $pair[1] && ($isSameColumn || in_array(self::DELETED, $pair, true))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * How many of the rows that are deleted by one column the kept record holds by another.
     *
     * @param  Place  $place
     * @param  array<array-key, self::DELETED>  $deleted  by stored key
     * @param  Place  $keptPlace
     */
    private function countKept(array $place, array $deleted, Model $other, array $keptPlace, Model $keep): int
    {
        if ($deleted === [] || $place['column'] === $keptPlace['column'] || ! $this->isSameTable($place, $keptPlace, $other)) {
            return 0;
        }

        return count(array_filter($this->rowsHeldByBoth($place, $other, $keptPlace, $keep), fn (array $keys): bool => isset($deleted[$keys[0]])));
    }

    /**
     * The keys that the rows of both relations have in each.
     *
     * @param  Place  $a
     * @param  array<array-key, self::*>  $effectsA
     * @param  Place  $b
     * @param  array<array-key, self::*>  $effectsB
     * @return list<array{string, string}>
     */
    private function sharedKeys(array $a, array $effectsA, array $b, array $effectsB, Model $record): array
    {
        if ($this->isSameRow($a, $b, $record)) {
            return array_map(fn (int|string $key): array => [(string) $key, (string) $key], array_keys(array_intersect_key($effectsA, $effectsB)));
        }

        return $this->rowsHeldByBoth($a, $record, $b, $record);
    }

    /**
     * The rows that point at one record by the first link and at one by the second, with their key in each.
     *
     * @param  Place  $a
     * @param  Place  $b
     * @return list<array{string, string}>
     */
    private function rowsHeldByBoth(array $a, Model $recordA, array $b, Model $recordB): array
    {
        $query = $this->schema->rows($this->schema->connectionName($recordA), $a['table'])->select([$a['rowKey'].' as a', $b['rowKey'].' as b']);

        foreach ([[$a, $recordA], [$b, $recordB]] as [$place, $record]) {
            $query->where($place['column'], '=', ModelDescriber::keyOf($record));

            if ($place['type'] !== null) {
                $query->where($place['type'], '=', $place['morphClass']);
            }
        }

        return array_map(fn (object $row): array => [RelatedRow::text($row->a ?? null), RelatedRow::text($row->b ?? null)], array_values(($this->isLocking ? $query->lockForUpdate() : $query)->get()->all()));
    }

    /**
     * @param  Place  $a
     * @param  Place  $b
     */
    private function conflict(string $relationA, array $a, string $relationB, array $b, int $count, Model $other): Conflict
    {
        // A relation whose rows don't pair offers no delete, so over two columns the picks can't always be the same.
        $advice = $a['column'] === $b['column'] ? 'Give a row the same pick in both' : 'Pick leave where it would be deleted';

        return new Conflict(ConflictKind::RelationsDisagree, $a['table'], array_values(array_unique([$a['column'], $b['column']])), $count, sprintf(
            'The relations %s and %s of %s %s hold the same rows in %s, and the picks for them differ: %d. %s, or name only one of the two.',
            $relationA, $relationB, $other::class, ModelDescriber::keyOf($other), $a['table'], $count, $advice,
        ));
    }

    /**
     * @param  Place  $a
     * @param  Place  $b
     */
    private function isSameTable(array $a, array $b, Model $record): bool
    {
        return $this->schema->isSameTable($this->schema->connectionName($record), $a['table'], $b['table']);
    }
}
