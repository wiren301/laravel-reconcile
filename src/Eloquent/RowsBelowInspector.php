<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Finds the rows that point at a related row that doesn't move, and so stay behind with it. Rows that a named relation
 * gives to a record don't count: they go their own way.
 *
 * @phpstan-import-type Place from RelationLists
 * @phpstan-import-type ForeignKey from SchemaCache
 *
 * @internal
 */
final readonly class RowsBelowInspector
{
    private const BATCH = 500;

    public function __construct(private SchemaCache $schema) {}

    /**
     * @param  list<RelatedRow>  $remaining  rows that stay, and rows that are only soft-deleted
     * @return list<Note>
     */
    public function inspect(Model $keep, Model $other, Reconciliation $settings, array $remaining): array
    {
        $connection = $this->schema->connectionName($other);
        $places = array_map(fn (RelationSettings $relation): array => RelationLists::place($other, $relation->name), $settings->relations());
        $notes = [];

        foreach (RelatedRow::byRelation($remaining) as $relation => $rows) {
            foreach ($this->schema->referencing($connection, $places[$relation]['table']) as $link) {
                $holders = array_filter($places, fn (array $place): bool => $this->schema->isSameTable($connection, $place['table'], $link['table']));
                $counts = [];

                foreach (array_chunk(array_map(strval(...), array_keys($rows)), self::BATCH) as $keys) {
                    foreach ($this->below($link, $places[$relation], $keys, $holders, $keep, $other)->get() as $row) {
                        $row = get_object_vars($row);
                        $counts[RelatedRow::text($row['reconcile_key'])] = is_numeric($row['reconcile_count']) ? (int) $row['reconcile_count'] : 0;
                    }
                }

                if ($counts !== []) {
                    $notes[] = $this->note($relation, $link, array_sum($counts), array_intersect_key($rows, $counts), $other);
                }
            }
        }

        return $notes;
    }

    /**
     * How many rows hang under each of these rows, by the key of the one above.
     *
     * @param  ForeignKey  $link
     * @param  Place  $place
     * @param  list<string>  $keys
     * @param  array<string, Place>  $holders  the relations that hold rows of the table that points
     */
    private function below(array $link, array $place, array $keys, array $holders, Model $keep, Model $other): Builder
    {
        $parents = $this->withoutRecords($this->schema->relatedRows($other, $place, $keys), $place['table'], $keep, $other)->select([$place['rowKey'].' as reconcile_key']);

        foreach ($link['foreign_columns'] as $position => $column) {
            $parents->addSelect(new ExactColumn($column, "reconcile_{$position}"));
        }

        $query = $this->withoutRecords($this->schema->rows($this->schema->connectionName($other), $link['table']), $link['table'], $keep, $other)
            ->joinSub($parents, 'reconcile_parents', function (JoinClause $join) use ($link): void {
                foreach ($link['columns'] as $position => $column) {
                    $join->on(new ExactColumn($column), '=', "reconcile_{$position}");
                }
            });

        foreach ($holders as $holder) {
            $query->where(fn (Builder $free): Builder => $holder['type'] === null
                ? $free->whereNull($holder['column'])
                : $free->whereNull($holder['column'])->orWhereNull($holder['type'])->orWhere($holder['type'], '!=', $holder['morphClass']));
        }

        return $query->select('reconcile_key')->selectRaw('count(*) as reconcile_count')->groupBy('reconcile_key');
    }

    private function withoutRecords(Builder $rows, string $table, Model $keep, Model $other): Builder
    {
        return $this->schema->isTableOf($other, $table)
            ? $rows->whereNotIn($other->getKeyName(), [ModelDescriber::keyOf($keep), ModelDescriber::keyOf($other)])
            : $rows;
    }

    /**
     * @param  ForeignKey  $link
     * @param  array<array-key, RelatedRow>  $rows
     */
    private function note(string $relation, array $link, int $count, array $rows, Model $other): Note
    {
        return new Note(NoteKind::RowsBelow, $link['table'], $link['columns'], $count, sprintf(
            'Also staying behind: %d in %s, soft-deleted ones included. They point through %s at rows of the relation %s that stay on %s %s (%s). To bring them along, let those rows move, or merge each pair first.',
            $count, $link['table'], implode(', ', $link['columns']), $relation, $other::class, ModelDescriber::keyOf($other), RelatedRow::names($rows),
        ));
    }
}
