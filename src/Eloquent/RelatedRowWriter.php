<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Builder as ModelBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Query\Builder;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Exceptions\StaleMerge;

/**
 * Moves rows of one named relation from the other record to the kept one, and deletes rows of it.
 *
 * Everything goes over the connection of the records. A related model can reach the same database under another name, and
 * that is a connection of its own, outside the transaction.
 *
 * @phpstan-import-type Link from RelationLists
 * @phpstan-import-type Place from RelationLists
 *
 * @internal
 */
final readonly class RelatedRowWriter
{
    private const BATCH = 500;

    /** @var Place */
    public array $place;

    /** @var Link */
    private HasMany|HasOne|MorphMany|MorphOne|BelongsToMany $relation;

    public function __construct(
        private RowReader $reader,
        private Model $other,
        private int|string $otherKey,
        private int|string $keepKey,
        private string $name,
    ) {
        $this->relation = RelationLists::resolve($other, $name);
        $this->place = RelationLists::place($other, $name);
        $this->place['related']->setConnection($other->getConnectionName());
    }

    /**
     * @param  list<string>  $keys
     * @param  bool  $isAll  whether the relation has no other rows
     */
    public function move(array $keys, bool $isAll, bool $rowByRow): void
    {
        if ($isAll && ! $rowByRow) {
            $this->expect(count($keys), $this->update());

            return;
        }

        foreach (array_chunk($keys, self::BATCH) as $batch) {
            $rowByRow ? $this->saveEach($batch) : $this->expect(count($batch), $this->update($batch));
        }
    }

    /**
     * Stops when a row that moved isn't on the kept record any more. What was written since can have taken it along: by a
     * foreign key that the checks don't see, a trigger or a model event.
     *
     * @param  list<string>  $keys
     */
    public function expectMoved(array $keys): void
    {
        foreach (array_chunk($keys, self::BATCH) as $batch) {
            if ($this->countMoved($batch) !== count($batch)) {
                throw CannotMerge::movedAway($this->other::class, $this->keepKey, $this->otherKey, $this->name);
            }
        }
    }

    /**
     * Stops when the other record still has a row that isn't one of these: it was added after the check. Counts rows,
     * because a pivot table can have a second one with the same key.
     *
     * @param  list<string>  $staying
     * @param  list<string>  $deleted
     */
    public function expectNoOther(array $staying, array $deleted): void
    {
        $left = array_map(RelatedRow::text(...), $this->table($this->otherKey)->lockForUpdate()->pluck($this->place['rowKey'])->all());
        // A deleted row is still there when its model soft-deletes, and a pivot row never is.
        $planned = $this->place['isPivot'] ? $staying : [...$staying, ...$deleted];

        $this->expect(count(array_intersect($planned, $left)), count($left));
    }

    /**
     * @param  list<string>  $keys
     */
    public function delete(array $keys): void
    {
        foreach (array_chunk($keys, self::BATCH) as $batch) {
            if ($this->place['isPivot']) {
                $this->expect(count($batch), $this->table($this->otherKey, $batch)->delete());

                continue;
            }

            foreach ($this->rows($batch) as $row) {
                if (! StoredValue::isTrashed($row) && ! $row->delete()) {
                    throw $this->cancelled($row, 'delete');
                }
            }
        }
    }

    /**
     * @param  list<string>|null  $keys
     */
    private function update(?array $keys = null): int
    {
        return $this->place['isPivot']
            ? $this->table($this->otherKey, $keys)->update($this->changes())
            : $this->models($keys)->update($this->changes());
    }

    /**
     * @param  list<string>  $keys
     */
    private function saveEach(array $keys): void
    {
        foreach ($this->rows($keys) as $row) {
            // As stored, because a mutator or a cast of the row could make another key of it.
            $row->setRawAttributes(array_replace($row->getAttributes(), $this->changes()));

            if (! $row->save()) {
                throw $this->cancelled($row, 'save');
            }
        }

        if ($this->countMoved($keys) !== count($keys)) {
            throw CannotMerge::notMoved($this->other::class, $this->keepKey, $this->otherKey, $this->name);
        }
    }

    /**
     * How many of the rows with these keys the kept record has, locked.
     *
     * @param  list<string>  $keys
     */
    private function countMoved(array $keys): int
    {
        // A row whose link is its primary key goes by the kept record's key now.
        $moved = $this->place['rowKey'] === $this->place['column'] ? [$this->keepKey] : $keys;

        return LockingRead::of($this->table($this->keepKey, $moved), [$this->place['rowKey']], true)->count();
    }

    /**
     * @param  list<string>  $keys
     * @return list<Model>
     */
    private function rows(array $keys): array
    {
        $rows = [];

        if ($this->relation instanceof BelongsToMany) {
            $query = $this->table($this->otherKey, $keys)->orderBy($this->place['rowKey'])->lockForUpdate();

            foreach ($this->reader->rows($query, $this->relation->newPivot()) as $attributes) {
                $row = $this->relation->newPivot(get_object_vars($attributes), true);
                // It would go by the columns of the record for these. changes() has the ones of the relation.
                $row->timestamps = false;
                $rows[] = $row;
            }
        } else {
            $rows = $this->reader->models($this->models($keys)->orderBy($this->place['rowKey'])->lockForUpdate());
        }

        $this->expect(count($keys), count($rows));

        return $rows;
    }

    /**
     * @return array<string, int|string>
     */
    private function changes(): array
    {
        $changes = [$this->place['column'] => $this->keepKey];

        if ($this->relation instanceof BelongsToMany && $this->relation->withTimestamps && in_array($this->relation->updatedAt(), $this->relation->getPivotColumns(), true)) {
            $changes[$this->relation->updatedAt()] = $this->relation->newPivot()->freshTimestampString();
        }

        return $changes;
    }

    /**
     * The rows as models without scopes, so that an update also touches their updated_at.
     *
     * @param  list<string>|null  $keys
     * @return ModelBuilder<Model>
     */
    private function models(?array $keys): ModelBuilder
    {
        $query = $this->place['related']->newModelQuery();
        $this->constrain($query->getQuery(), $this->otherKey, $keys);

        return $query;
    }

    /**
     * @param  list<int|string>|null  $keys
     */
    private function table(int|string $record, ?array $keys = null): Builder
    {
        return $this->constrain($this->other->getConnection()->table($this->place['table']), $record, $keys);
    }

    /**
     * @param  list<int|string>|null  $keys
     */
    private function constrain(Builder $query, int|string $record, ?array $keys): Builder
    {
        $query->where($this->place['column'], '=', $record);

        if ($this->place['type'] !== null) {
            $query->where($this->place['type'], '=', $this->place['morphClass']);
        }

        return $keys === null ? $query : $query->whereIn($this->place['rowKey'], $keys);
    }

    private function expect(int $planned, int $actual): void
    {
        if ($planned !== $actual) {
            throw StaleMerge::for($this->other::class, $this->keepKey, $this->otherKey);
        }
    }

    private function cancelled(Model $row, string $action): CannotMerge
    {
        $key = ModelDescriber::keyOf($row) ?? RelatedRow::text($row->getAttributes()[$this->place['rowKey']] ?? null);

        return CannotMerge::cancelled($this->other::class, $this->keepKey, $this->otherKey, $row::class, $key, $action);
    }
}
