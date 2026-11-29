<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\CannotDescribe;

/**
 * Loads the rows behind a named relation by its link columns alone, so no scope or soft delete hides one.
 *
 * @phpstan-type Link HasMany<Model, Model>|HasOne<Model, Model>|MorphMany<Model, Model>|MorphOne<Model, Model>|BelongsToMany<Model, Model>
 * @phpstan-type Row array{key: string, identity: mixed, snapshot: Snapshot}
 */
final readonly class RelationLists
{
    private const BATCH = 500;

    /**
     * Pairs by the same rules as the diff; any other pairing would leave a pair with fields that were never loaded.
     */
    public function __construct(private Sameness $sameness) {}

    /**
     * @return Link
     */
    public static function resolve(Model $model, string $name): HasMany|HasOne|MorphMany|MorphOne|BelongsToMany
    {
        // Without the relation's own constraints, every where left is one the model wrote.
        $relation = $model->isRelation($name) ? Relation::noConstraints(fn (): mixed => $model->{$name}()) : null;

        if (! $relation instanceof Relation) {
            throw CannotDescribe::field($model::class, $name, 'it is not a relation');
        }

        if (! $relation instanceof HasMany && ! $relation instanceof HasOne && ! $relation instanceof MorphMany
            && ! $relation instanceof MorphOne && ! $relation instanceof BelongsToMany) {
            throw CannotDescribe::field($model::class, $name, sprintf('relation type %s is not supported', class_basename($relation)));
        }

        $oneOfMany = ($relation instanceof HasOne || $relation instanceof MorphOne) && $relation->isOneOfMany();

        if ($oneOfMany || $relation->getBaseQuery()->wheres !== []) {
            throw CannotDescribe::field($model::class, $name, 'it names a filtered relation; name the base relation');
        }

        return $relation;
    }

    /**
     * Every compared field of every row.
     *
     * @return Snapshot|list<Snapshot>|null
     */
    public function load(Model $parent, Field $field): Snapshot|array|null
    {
        $rows = $this->rows($parent, $field, $this->columns($parent, $field));

        if ($field->type === FieldType::RecordList) {
            return array_column($rows, 'snapshot');
        }

        if (count($rows) > 1) {
            throw CannotDescribe::field($parent::class, $field->name, 'the record has more than one row for this has-one relation');
        }

        return $rows[0]['snapshot'] ?? null;
    }

    /**
     * The keys of every row, and the compared fields of rows that pair.
     *
     * @return array{Snapshot|list<Snapshot>|null, Snapshot|list<Snapshot>|null}
     */
    public function loadPair(Model $a, Model $b, Field $field): array
    {
        if ($field->type !== FieldType::RecordList) {
            return [$this->load($a, $field), $this->load($b, $field)];
        }

        $left = $this->rows($a, $field, $this->item($a, $field)->key);
        $right = $this->rows($b, $field, $this->item($b, $field)->key);

        return [$this->complete($a, $field, $left, $right), $this->complete($b, $field, $right, $left)];
    }

    /**
     * @param  list<Row>  $rows
     * @param  list<Row>  $others
     * @return list<Snapshot>
     */
    private function complete(Model $parent, Field $field, array $rows, array $others): array
    {
        $paired = array_flip(array_intersect(array_column($rows, 'key'), array_column($others, 'key')));
        $identities = array_column(array_filter($rows, fn (array $row): bool => isset($paired[$row['key']])), 'identity');
        $complete = [];

        foreach (array_chunk($identities, self::BATCH) as $batch) {
            foreach ($this->rows($parent, $field, $this->columns($parent, $field), $batch) as $row) {
                $complete[$row['key']] = $row['snapshot'];
            }
        }

        $snapshots = [];

        // A paired row deleted since its key was read is left out, never compared as a row of nulls.
        foreach ($rows as $row) {
            if (! isset($paired[$row['key']])) {
                $snapshots[] = $row['snapshot'];
            } elseif (isset($complete[$row['key']])) {
                $snapshots[] = $complete[$row['key']];
            }
        }

        return $snapshots;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<mixed>|null  $identities
     * @return list<Row>
     */
    private function rows(Model $parent, Field $field, array $columns, ?array $identities = null): array
    {
        $relation = self::resolve($parent, $field->name);
        $pivot = $relation instanceof BelongsToMany;
        $key = $this->parentKey($parent, $field->name, $pivot ? $relation->getParentKeyName() : $relation->getLocalKeyName());

        // where(column, null) would become "is null" and match rows without a parent.
        if ($key === null) {
            return [];
        }

        $item = $this->item($parent, $field);
        $row = $pivot ? $relation->newPivot() : $relation->getRelated();
        $identity = $pivot ? $relation->getRelatedPivotKeyName() : $row->getKeyName();
        $query = $this->linked($relation, $key)->select(array_values(array_unique([$identity, ...$columns])));

        if ($identities !== null) {
            $query->whereIn($identity, $identities);
        }

        foreach ($item->key as $column) {
            $query->orderBy($column);
        }

        $rows = [];

        foreach ($row->newQueryWithoutScopes()->hydrate($query->get()->all()) as $model) {
            // A pivot row without its foreign key would match other parents' rows if someone saved or deleted it.
            $snapshot = new Snapshot($item, CastTypes::read($model, $columns), $pivot ? null : $model);

            $rows[] = [
                'key' => $this->sameness->itemKey($item, $snapshot, $parent::class, $field->name)->id(),
                'identity' => $model->getAttributes()[$identity] ?? null,
                'snapshot' => $snapshot,
            ];
        }

        return $rows;
    }

    /**
     * @param  Link  $relation
     */
    private function linked(HasMany|HasOne|MorphMany|MorphOne|BelongsToMany $relation, mixed $key): Builder
    {
        $query = $relation instanceof BelongsToMany
            ? $relation->newPivotStatement()->where($relation->getForeignPivotKeyName(), '=', $key)
            : $relation->getRelated()->newQueryWithoutScopes()->toBase()->where($relation->getForeignKeyName(), '=', $key);

        return $relation instanceof MorphOneOrMany || $relation instanceof MorphToMany
            ? $query->where($relation->getMorphType(), '=', $relation->getMorphClass())
            : $query;
    }

    private function parentKey(Model $parent, string $relation, string $column): mixed
    {
        if ($parent->exists && ! array_key_exists($column, $parent->getAttributes())) {
            throw CannotDescribe::field($parent::class, $relation, sprintf('the record was loaded without its %s', $column));
        }

        return $parent->getAttribute($column);
    }

    /**
     * @return list<string>
     */
    private function columns(Model $parent, Field $field): array
    {
        return array_map(fn (Field $field): string => $field->name, $this->item($parent, $field)->fields);
    }

    private function item(Model $parent, Field $field): Shape
    {
        return $field->shape ?? throw CannotDescribe::field($parent::class, $field->name, 'it has no item shape');
    }
}
