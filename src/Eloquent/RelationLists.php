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
 * @phpstan-type Place array{table: string, column: string, type: string|null, morphClass: string, rowKey: string, isPivot: bool, related: Model, relatedKey: string}
 *
 * @internal
 */
final readonly class RelationLists
{
    private const BATCH = 500;

    private const TRASHED = 'trashed';

    /**
     * Pairs by the same rules as the diff; any other pairing would leave a pair with fields that were never loaded.
     */
    public function __construct(private Sameness $sameness) {}

    /**
     * @param  array<string, mixed>  $raw  the record's own columns as stored, see ModelDescriber::rawValues()
     * @return Link
     */
    public static function resolve(Model $model, string $name, array $raw = []): HasMany|HasOne|MorphMany|MorphOne|BelongsToMany
    {
        // On a copy: a relation this method reads would stay loaded on the record, and would be empty when the
        // record was loaded without the column it goes by.
        $copy = (clone $model)->setRawAttributes(array_replace($model->getAttributes(), $raw));
        $relation = $model->isRelation($name) ? $copy->{$name}() : null;

        if (! $relation instanceof Relation) {
            throw CannotDescribe::field($model::class, $name, 'it is not a relation');
        }

        if (! $relation instanceof HasMany && ! $relation instanceof HasOne && ! $relation instanceof MorphMany
            && ! $relation instanceof MorphOne && ! $relation instanceof BelongsToMany) {
            throw CannotDescribe::field($model::class, $name, sprintf('relation type %s is not supported', class_basename($relation)));
        }

        if (self::isFiltered($relation)) {
            throw CannotDescribe::field($model::class, $name, 'it names a filtered relation; name the base relation');
        }

        return $relation;
    }

    /**
     * Where the rows of a relation are and how they point at the record: in a child table or in a pivot table. The
     * related key is the column of the related table that such a row goes by.
     *
     * @return Place
     */
    public static function place(Model $model, string $name): array
    {
        $relation = self::resolve($model, $name);
        $related = $relation->getRelated();
        $isPivot = $relation instanceof BelongsToMany;
        $isMorph = $relation instanceof MorphOneOrMany || $relation instanceof MorphToMany;

        return [
            'table' => $isPivot ? $relation->getTable() : $related->getTable(),
            'column' => $isPivot ? $relation->getForeignPivotKeyName() : $relation->getForeignKeyName(),
            'type' => $isMorph ? $relation->getMorphType() : null,
            'morphClass' => $isMorph ? $relation->getMorphClass() : '',
            'rowKey' => $isPivot ? $relation->getRelatedPivotKeyName() : $related->getKeyName(),
            'isPivot' => $isPivot,
            'related' => $related,
            'relatedKey' => $isPivot ? $relation->getRelatedKeyName() : $related->getKeyName(),
        ];
    }

    /**
     * The column of the record itself that a relation's rows point at.
     *
     * @param  Link  $relation
     */
    public static function recordKeyName(HasMany|HasOne|MorphMany|MorphOne|BelongsToMany $relation): string
    {
        return $relation instanceof BelongsToMany ? $relation->getParentKeyName() : $relation->getLocalKeyName();
    }

    /**
     * Laravel adds a relation's own wheres first and in a fixed order, so anything else in the list is the model's.
     *
     * @param  Link  $relation
     */
    private static function isFiltered(HasMany|HasOne|MorphMany|MorphOne|BelongsToMany $relation): bool
    {
        if (($relation instanceof HasOne || $relation instanceof MorphOne) && $relation->isOneOfMany()) {
            return true;
        }

        $key = $relation instanceof BelongsToMany ? $relation->getQualifiedForeignPivotKeyName() : $relation->getQualifiedForeignKeyName();
        // A record without a key, such as the new one a shape is built from, turns "= key" into "is null".
        $isKey = [$key, ['Basic', 'Null']];

        $own = match (true) {
            $relation instanceof MorphToMany => [$isKey, [$relation->getQualifiedMorphTypeName(), ['Basic']]],
            $relation instanceof BelongsToMany => [$isKey],
            $relation instanceof MorphOneOrMany => [[$relation->getQualifiedMorphType(), ['Basic']], $isKey, [$key, ['NotNull']]],
            default => [$isKey, [$key, ['NotNull']]],
        };

        $wheres = $relation->getBaseQuery()->wheres;

        if (count($wheres) !== count($own)) {
            return true;
        }

        foreach ($own as $position => [$column, $types]) {
            $where = $wheres[$position] ?? null;

            if (! is_array($where) || ($where['column'] ?? null) !== $column || ! in_array($where['type'] ?? null, $types, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every compared field of every row.
     *
     * @param  array<string, mixed>  $raw
     * @return Snapshot|list<Snapshot>|null
     */
    public function load(Model $parent, array $raw, Field $field, bool $isLocking = false): Snapshot|array|null
    {
        $rows = $this->rows($parent, $raw, $field, $this->columns($parent, $field), $isLocking);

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
     * @param  array<string, mixed>  $rawA
     * @param  array<string, mixed>  $rawB
     * @return array{Snapshot|list<Snapshot>|null, Snapshot|list<Snapshot>|null}
     */
    public function loadPair(Model $a, array $rawA, Model $b, array $rawB, Field $field, bool $isLocking = false): array
    {
        if ($field->type !== FieldType::RecordList) {
            return [$this->load($a, $rawA, $field, $isLocking), $this->load($b, $rawB, $field, $isLocking)];
        }

        $left = $this->rows($a, $rawA, $field, $this->item($a, $field)->key, $isLocking);
        $right = $this->rows($b, $rawB, $field, $this->item($b, $field)->key, $isLocking);

        return [$this->complete($a, $rawA, $field, $left, $right, $isLocking), $this->complete($b, $rawB, $field, $right, $left, $isLocking)];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<Row>  $rows
     * @param  list<Row>  $others
     * @return list<Snapshot>
     */
    private function complete(Model $parent, array $raw, Field $field, array $rows, array $others, bool $isLocking): array
    {
        $paired = array_flip(array_intersect(array_column($rows, 'key'), array_column($others, 'key')));
        $identities = array_column(array_filter($rows, fn (array $row): bool => isset($paired[$row['key']])), 'identity');
        $complete = [];

        foreach (array_chunk($identities, self::BATCH) as $batch) {
            foreach ($this->rows($parent, $raw, $field, $this->columns($parent, $field), $isLocking, $batch) as $row) {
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
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $columns
     * @param  list<mixed>|null  $identities
     * @return list<Row>
     */
    private function rows(Model $parent, array $raw, Field $field, array $columns, bool $isLocking, ?array $identities = null): array
    {
        $relation = self::resolve($parent, $field->name, $raw);
        $pivot = $relation instanceof BelongsToMany;
        $key = $this->parentKey($parent, $raw, $field->name, self::recordKeyName($relation));

        // where(column, null) would become "is null" and match rows without a parent.
        if ($key === null) {
            return [];
        }

        $item = $this->item($parent, $field);
        $row = $pivot ? $relation->newPivot() : $relation->getRelated();
        $identity = $pivot ? $relation->getRelatedPivotKeyName() : $row->getKeyName();
        $trashedBy = $pivot ? null : ModelDescriber::deletedAtColumn($row);
        $query = $this->linked($relation, $key)->select(array_values(array_unique(array_filter([$identity, $trashedBy, ...$columns], is_string(...)))));

        if ($identities !== null) {
            $query->whereIn($identity, $identities);
        }

        foreach ($item->key as $column) {
            $query->orderBy($column);
        }

        if ($isLocking) {
            $query->lockForUpdate();
        }

        $rows = [];

        foreach ($row->newQueryWithoutScopes()->hydrate($query->get()->all()) as $model) {
            // Only in a list that pairs on columns: those can be the same in a live and a soft-deleted row, a primary key can't.
            $group = ! $pivot && ! in_array($item->key, [[], [$identity]], true) && StoredValue::isTrashed($model) ? self::TRASHED : null;
            // A pivot row without its foreign key would match other parents' rows if someone saved or deleted it.
            $snapshot = new Snapshot($item, CastTypes::read($model, $columns), $pivot ? null : $model, $group);

            $rows[] = [
                'key' => $this->sameness->itemKey($item, $snapshot, $parent::class, $field->name)->id(),
                'identity' => StoredValue::of($model, $identity),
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

        if ($relation instanceof MorphOneOrMany || $relation instanceof MorphToMany) {
            $query->where($relation->getMorphType(), '=', $relation->getMorphClass());
        }

        return $query->useWritePdo();
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parentKey(Model $parent, array $raw, string $relation, string $column): mixed
    {
        if (array_key_exists($column, $raw)) {
            return $raw[$column];
        }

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
