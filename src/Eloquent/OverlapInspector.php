<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds rows that two named relations hold and that can't get both of their picks. Two relations hold the same rows when
 * they go by the same link, and can share some when each goes by a column of its own in one table.
 *
 * @phpstan-import-type Place from RelationLists
 */
final readonly class OverlapInspector
{
    private const MOVES = 'moves';

    private const STAYS = 'stays';

    private const DELETED = 'deleted';

    public function __construct(private SchemaCache $schema) {}

    /**
     * @param  list<RelatedRow>  $moving
     * @param  list<RelatedRow>  $staying
     * @param  list<RelatedRow>  $deleting
     * @return list<Conflict>
     */
    public function inspect(Model $other, Reconciliation $settings, array $moving, array $staying, array $deleting): array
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
     * @param  array<array-key, self::*>  $effectsA  by stored key
     * @param  Place  $b
     * @param  array<array-key, self::*>  $effectsB
     */
    private function countDisagreeing(array $a, array $effectsA, array $b, array $effectsB, Model $record): int
    {
        $isSameLink = $this->isSameLink($a, $b, $record);

        if (! $this->isSameRow($a, $b, $record)) {
            // The same rows under other keys can't be matched, which only matters when they don't all move.
            $isAllMoving = array_diff([...$effectsA, ...$effectsB], [self::MOVES]) === [];

            return $isSameLink && ! $isAllMoving ? count($effectsA) : 0;
        }

        $count = 0;

        foreach (array_intersect_key($effectsA, $effectsB) as $key => $effect) {
            $pair = [$effect, $effectsB[$key]];

            // By a column of its own each, a row can move by one and stay by the other, or move and then be deleted.
            if ($pair[0] !== $pair[1] && ($isSameLink || ! in_array(self::MOVES, $pair, true))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  Place  $a
     * @param  Place  $b
     */
    private function conflict(string $relationA, array $a, string $relationB, array $b, int $count, Model $other): Conflict
    {
        return new Conflict(ConflictKind::RelationsDisagree, $a['table'], array_values(array_unique([$a['column'], $b['column']])), $count, sprintf(
            'The relations %s and %s of %s %s hold the same rows in %s, and the picks for them differ: %d. Give a row the same pick in both, or name only one of the two.',
            $relationA, $relationB, $other::class, ModelDescriber::keyOf($other), $a['table'], $count,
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
