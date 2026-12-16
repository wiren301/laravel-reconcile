<?php

namespace IonDonos\Reconcile\Eloquent;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Exceptions\MergeBlocked;
use IonDonos\Reconcile\Log\ChangeRecorder;

/**
 * Writes a merge in one transaction. Whatever stops it rolls all of it back.
 *
 * @internal
 */
final readonly class ModelMergeWriter
{
    public function __construct(
        private SchemaCache $schema,
        private ModelDescriber $describer,
        private OverlapInspector $overlaps,
        private RowReader $reader,
        private ChangeRecorder $recorder,
    ) {}

    /**
     * @param  Model  $model  of the class and on the connection of the two records
     * @param  Closure(Model, Model): MergeWork  $check  checks the plan against the locked records, the kept one first
     */
    public function write(Model $model, int|string $keepKey, int|string $otherKey, Reconciliation $settings, Closure $check): MergeResult
    {
        $this->readSchema($model, $settings);
        ChangeRecorder::isLogged($model) ? $this->recorder->prepare($model) : null;

        return $model->getConnection()->transaction(function () use ($model, $keepKey, $otherKey, $check): MergeResult {
            $records = $this->read($model, $keepKey, $otherKey);
            $work = $check(
                $records[$keepKey] ?? throw CannotMerge::notStored($model::class, $keepKey, $otherKey, 'kept'),
                $records[$otherKey] ?? throw CannotMerge::notStored($model::class, $keepKey, $otherKey, 'other'),
            );

            return $this->recorder->during($work->keep, $work->other, fn (): MergeResult => $this->merge($work));
        });
    }

    /**
     * Everything the checks need to know of the tables, so that the records aren't locked while it is read.
     */
    private function readSchema(Model $model, Reconciliation $settings): void
    {
        $connection = $this->schema->connectionName($model);
        $this->describer->shape($model::class);
        $this->schema->columns($connection, $model->getTable());
        $this->schema->indexes($connection, $model->getTable());
        $this->schema->referencing($connection, $model->getTable());

        foreach ($settings->relations() as $relation) {
            $place = RelationLists::place($model, $relation->name);
            $this->schema->indexes($this->schema->connectionName($place['related']), $place['table']);
            $this->schema->referencing($connection, $place['table']);
            // Rows are written over the connection of the records, which can be another name for the same one.
            $this->schema->columns($connection, $place['table']);
        }
    }

    /**
     * The records that are there, by key, and locked. One query in key order: merges of the same two records, in either
     * direction, wait for each other and can't deadlock.
     *
     * @return array<int|string, Model>
     */
    private function read(Model $model, int|string ...$keys): array
    {
        $records = [];

        foreach ($this->reader->models($model->newModelQuery()->whereIn($model->getKeyName(), $keys)->orderBy($model->getKeyName())->lockForUpdate()) as $record) {
            $records[ModelDescriber::keyOf($record) ?? ''] = $record;
        }

        return $records;
    }

    /**
     * The order matters: a unique value must be free before the kept record takes it, and the checks count on the fields
     * being written before any row moves.
     */
    private function merge(MergeWork $work): MergeResult
    {
        if ($work->preview->isBlocked()) {
            throw MergeBlocked::because($work->preview->conflicts);
        }

        [$keepBefore, $otherBefore] = [$work->keep->getRawOriginal(), $work->other->getRawOriginal()];
        $taken = array_keys($work->preview->fieldChoices, Choice::Take->value, true);
        $before = $this->stored($work->keep, $taken);

        if ($work->preview->uniqueMoves !== []) {
            $this->query($work->other, $work->otherKey)->update(array_fill_keys(array_keys($work->preview->uniqueMoves), null));
        }

        if ($taken !== []) {
            $this->writeFields($work, $this->stored($work->other, $taken));
        }

        $writers = $this->writers($work);
        $counts = $this->countMoving($work, $writers);
        $this->writeRows($work, $writers);
        $deleted = $this->retire($work);
        $records = $this->read($work->keep, $work->keepKey, $work->otherKey);
        $kept = $records[$work->keepKey] ?? throw CannotMerge::notStored($work->keep::class, $work->keepKey, $work->otherKey, 'kept');
        $this->expectMoved($work, $writers, $counts);
        $after = $this->stored($kept, $taken);

        $result = new MergeResult(
            $work->keep::class,
            $work->keepKey,
            $work->otherKey,
            // What is stored now: an event of the model can have changed a value on its way in.
            array_map(fn (string $column): array => ['from' => $before[$column], 'to' => $after[$column]], array_combine($taken, $taken)),
            $work->preview->uniqueMoves,
            $work->moving,
            $work->staying,
            $work->deleting,
            $work->settings->retirement() ?? Retire::SoftDelete,
        );
        $retired = $records[$work->otherKey] ?? $deleted;

        if (ChangeRecorder::isLogged($kept)) {
            $this->recorder->recordMerge($kept, $keepBefore, $records[$work->otherKey] ?? null, $otherBefore, $result);
        }

        $work->keep->getConnection()->afterCommit(fn () => RecordsMerged::dispatch($kept, $retired, $result));

        return $result;
    }

    /**
     * @param  array<string, mixed>  $values  as the other record stores them
     */
    private function writeFields(MergeWork $work, array $values): void
    {
        $keep = $work->keep;
        $values = array_map(StoredValue::exact(...), $values);
        // Not a spread, which renumbers a column that is called 2024.
        $keep->setRawAttributes(array_replace($keep->getAttributes(), $values));

        // A save leaves out a value that the model's cast takes for the old one, such as another moment in the same second.
        $skipped = array_diff_key($values, $keep->getDirty());

        if ($skipped !== []) {
            $this->query($keep, $work->keepKey)->update($skipped);
        }

        if (! $keep->save()) {
            throw $this->cancelled($work, $work->keepKey, 'save');
        }
    }

    /**
     * @return array<string, RelatedRowWriter> by relation, in the order in which they move their rows
     */
    private function writers(MergeWork $work): array
    {
        $relations = $work->settings->relations();
        $writers = array_map(fn (RelationSettings $relation): RelatedRowWriter => new RelatedRowWriter(
            $this->reader, $work->other, $work->otherKey, $work->keepKey, $relation->name,
        ), $relations);

        // A relation that gives rows another key goes last, because the others find them by the key they had. And the first
        // of two relations over the same link moves the rows, so the one that asks to save each goes before the other.
        $rank = fn (string $name): array => [
            array_filter($writers, fn (RelatedRowWriter $writer): bool => $this->linksByKeyOf($writer, $writers[$name], $work->other)) !== [],
            ! $relations[$name]->rowByRow,
        ];
        uksort($writers, fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return $writers;
    }

    /**
     * The keys that rows of a relation have once everything moved. A row can move by a link that is its key, whether or not
     * this relation moves it.
     *
     * @param  array<string, RelatedRowWriter>  $writers
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function keysAfter(MergeWork $work, array $writers, RelatedRowWriter $writer, array $keys): array
    {
        foreach ($writers as $name => $link) {
            if ($work->moving[$name] !== [] && $this->linksByKeyOf($writer, $link, $work->other)) {
                return array_map(fn (string $key): string => $key === (string) $work->otherKey ? (string) $work->keepKey : $key, $keys);
            }
        }

        return $keys;
    }

    /**
     * Whether a relation links by the column that the rows of another one go by, so that a row it moves gets another key.
     */
    private function linksByKeyOf(RelatedRowWriter $writer, RelatedRowWriter $link, Model $record): bool
    {
        return $link->place['column'] === $writer->place['rowKey']
            && $this->schema->isSameTable($this->schema->connectionName($record), $link->place['table'], $writer->place['table']);
    }

    /**
     * @param  array<string, RelatedRowWriter>  $writers
     */
    private function writeRows(MergeWork $work, array $writers): void
    {
        $done = $deleted = [];

        foreach ($writers as $name => $writer) {
            if (! $this->isMoved($writer, $done, $work->other)) {
                $writer->move($work->moving[$name], $work->staying[$name] === [] && $work->deleting[$name] === [], $work->settings->relations()[$name]->rowByRow);
            }

            $done[$name] = $writer;
        }

        foreach ($work->deleteSteps as $step) {
            foreach (array_intersect_key($writers, $step) as $name => $writer) {
                $keys = $step[$name];

                foreach ($deleted as $earlier => $gone) {
                    if ($this->overlaps->isSameRow($writers[$earlier]->place, $writer->place, $work->other)) {
                        $keys = array_values(array_diff($keys, $gone));
                    }
                }

                $writer->delete($keys);
                $deleted[$name] = [...$deleted[$name] ?? [], ...$keys];
            }
        }

        foreach ($writers as $name => $writer) {
            $writer->expectNoOther($this->keysAfter($work, $writers, $writer, array_column($work->staying[$name], 'key')), $work->deleting[$name]);
        }
    }

    /**
     * @param  array<string, RelatedRowWriter>  $earlier
     */
    private function isMoved(RelatedRowWriter $writer, array $earlier, Model $record): bool
    {
        foreach ($earlier as $one) {
            if ($this->overlaps->isSameLink($one->place, $writer->place, $record)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Model the other record as it was last
     */
    private function retire(MergeWork $work): Model
    {
        // Read again, because events of the model get it: the copy in the plan still has the values that moved.
        $other = $this->read($work->other, $work->otherKey)[$work->otherKey]
            ?? throw CannotMerge::notStored($work->other::class, $work->keepKey, $work->otherKey, 'other');
        $how = $work->settings->retirement();

        if ($how === Retire::Mark) {
            $this->query($other, $work->otherKey)->update([(string) $work->settings->markColumn() => $work->keepKey]);
        } elseif (! ($how === Retire::Delete ? $other->forceDelete() : $other->delete())) {
            throw $this->cancelled($work, $work->otherKey, 'delete');
        }

        return $other;
    }

    /**
     * How many rows the kept record has with the keys of those that move, per relation.
     *
     * @param  array<string, RelatedRowWriter>  $writers
     * @return array<string, int>
     */
    private function countMoving(MergeWork $work, array $writers): array
    {
        $counts = [];

        foreach ($writers as $name => $writer) {
            $counts[$name] = $writer->countKept($this->keysAfter($work, $writers, $writer, $work->moving[$name]));
        }

        return $counts;
    }

    /**
     * Checks what the result calls moved, at the very end: what was written since can have taken a row along, by a foreign
     * key that the checks don't see, a trigger or a model event. Retiring the other record can do that as well.
     *
     * @param  array<string, RelatedRowWriter>  $writers
     * @param  array<string, int>  $before  what countMoving() gave before any row moved
     */
    private function expectMoved(MergeWork $work, array $writers, array $before): void
    {
        foreach ($this->countMoving($work, $writers) as $name => $count) {
            $gone = $this->isDeletedRow($work, $writers[$name], $work->moving[$name]) ? 1 : 0;

            if ($count < $before[$name] + count($work->moving[$name]) - $gone) {
                throw CannotMerge::movedAway($work->other::class, $work->keepKey, $work->otherKey, $name);
            }
        }
    }

    /**
     * Whether the other record was one of the counted rows itself, and is deleted now. That is meant.
     *
     * @param  list<string>  $moving
     */
    private function isDeletedRow(MergeWork $work, RelatedRowWriter $writer, array $moving): bool
    {
        if ($work->settings->retirement() !== Retire::Delete || $writer->place['isPivot'] || ! $this->schema->isTableOf($work->other, $writer->place['table'])) {
            return false;
        }

        $stored = fn (string $column): string => RelatedRow::text(StoredValue::of($work->other, $column));

        return in_array($stored($writer->place['rowKey']), $moving, true)
            && in_array($stored($writer->place['column']), [(string) $work->keepKey, (string) $work->otherKey], true);
    }

    /**
     * @return Builder<Model>
     */
    private function query(Model $record, int|string $key): Builder
    {
        return $record->newModelQuery()->where($record->getKeyName(), '=', $key);
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function stored(Model $record, array $columns): array
    {
        $values = [];

        foreach ($columns as $column) {
            $values[$column] = StoredValue::of($record, $column);
        }

        return $values;
    }

    private function cancelled(MergeWork $work, int|string $key, string $action): CannotMerge
    {
        return CannotMerge::cancelled($work->keep::class, $work->keepKey, $work->otherKey, $work->keep::class, $key, $action);
    }
}
