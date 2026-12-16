<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Rule;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\Describer;
use IonDonos\Reconcile\Describers\SnapshotsPairs;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use ReflectionClass;
use Stringable;

/** @internal */
final class ModelDescriber implements Describer, SnapshotsPairs
{
    /** @var array<class-string<Model>, Shape> */
    private array $shapes = [];

    /** @var array<class-string<Model>, list<Field>> */
    private array $columnFields = [];

    /** @var array<class-string<Model>, Reconciliation> */
    private array $settings = [];

    public function __construct(private readonly SchemaCache $schema, private readonly RelationLists $lists) {}

    public function supports(object|string $subject): bool
    {
        return is_a($subject, Model::class, true) && (new ReflectionClass($subject))->isInstantiable();
    }

    public function settings(Model|string $model): Reconciliation
    {
        $class = $this->classOf($model);

        if (isset($this->settings[$class])) {
            return $this->settings[$class];
        }

        $instance = new $class;
        $reconciliation = new Reconciliation($class);

        // Another package or the app itself can have a method by that name, which can do anything.
        if (in_array(Reconcilable::class, class_uses_recursive($class), true) && method_exists($instance, 'reconcile')) {
            $configured = $instance->reconcile($reconciliation);
            $reconciliation = $configured instanceof Reconciliation ? $configured : $reconciliation;
        }

        return $this->settings[$class] = $reconciliation;
    }

    public function shape(string $class): Shape
    {
        $class = $this->classOf($class);

        return $this->shapes[$class] ??= $this->describe(new $class);
    }

    /**
     * @return list<Field>
     */
    public function columnFields(Model $model): array
    {
        return $this->columnFields[$model::class] ??= $this->describeColumns($model);
    }

    public function snapshot(object $subject): Snapshot
    {
        if (! $subject instanceof Model) {
            throw CannotDescribe::noDescriber($subject::class);
        }

        $raw = $this->rawValues($subject);
        $values = $this->castValues($subject, $raw);

        foreach ($this->relationFields($subject) as $field) {
            $values[$field->name] = $this->lists->load($subject, $raw, $field);
        }

        return new Snapshot($this->shape($subject::class), $values, $subject);
    }

    /**
     * @param  bool  $isLocking  inside a merge, where every row that is read has to be locked
     */
    public function snapshotPair(object $a, object $b, bool $isLocking = false): array
    {
        if (! $a instanceof Model || ! $b instanceof Model) {
            throw CannotDescribe::noDescriber($a instanceof Model ? $b::class : $a::class);
        }

        $rawA = $this->rawValues($a, $isLocking);
        $rawB = $this->rawValues($b, $isLocking);
        $left = $this->castValues($a, $rawA);
        $right = $this->castValues($b, $rawB);

        foreach ($this->relationFields($a) as $field) {
            [$left[$field->name], $right[$field->name]] = $this->lists->loadPair($a, $rawA, $b, $rawB, $field, $isLocking);
        }

        return [new Snapshot($this->shape($a::class), $left, $a), new Snapshot($this->shape($b::class), $right, $b)];
    }

    /**
     * The described columns as stored, without casts. A column the record was loaded without is read from the database.
     *
     * @return array<string, mixed>
     */
    public function rawValues(Model $model, bool $isLocking = false): array
    {
        $columns = array_map(fn (Field $field): string => $field->name, $this->columnFields($model));
        $loaded = $model->getAttributes();
        $missing = array_values(array_diff($columns, array_keys($loaded)));

        if ($model->exists && $missing !== []) {
            $loaded += $this->storedValues($model, $missing, $isLocking);
        }

        $values = [];

        foreach ($columns as $column) {
            $values[$column] = $loaded[$column] ?? null;
        }

        return $values;
    }

    /**
     * What the database holds in these columns, whatever the model says.
     *
     * @param  non-empty-list<string>  $columns
     * @return array<string, mixed>
     */
    public function storedValues(Model $model, array $columns, bool $isLocking = false): array
    {
        $keyName = $model->getKeyName();
        $key = self::keyOf($model);

        if ($key === null) {
            throw CannotDescribe::field($model::class, $columns[0], sprintf('the record was loaded without it and without its %s', $keyName));
        }

        $query = $model->newModelQuery()->toBase()->useWritePdo()->where($keyName, '=', $key);
        $row = ($isLocking ? $query->lockForUpdate() : $query)->first($columns)
            ?? throw CannotDescribe::field($model::class, $columns[0], 'it was not loaded and the record is no longer in the database');

        $values = [];

        foreach ($columns as $column) {
            $values[$column] = $row->{$column};
        }

        return $values;
    }

    /**
     * The primary key as stored, even when the model changed it without saving.
     */
    public static function keyOf(Model $model): int|string|null
    {
        $key = $model->getRawOriginal($model->getKeyName()) ?? $model->getAttributes()[$model->getKeyName()] ?? null;

        // A record created with an object for a key, such as a Uuid, holds that object until it is read again.
        $key = $key instanceof Stringable ? (string) $key : $key;

        return is_int($key) || is_string($key) ? $key : null;
    }

    /**
     * The column that tells a soft-deleted record from a live one, or null when the model has no soft deletes.
     */
    public static function deletedAtColumn(Model $model): ?string
    {
        $column = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;

        return is_string($column) ? $column : null;
    }

    private function describe(Model $model): Shape
    {
        $fields = $this->columnFields($model);

        foreach ($this->settings($model)->relations() as $relation) {
            $fields[] = $this->relationField($model, $relation);
        }

        return new Shape($model::class, $fields);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function castValues(Model $model, array $raw): array
    {
        // On a copy: a class cast reads from its model's attributes and keeps its result on that model.
        return CastTypes::read((clone $model)->setRawAttributes($raw), array_keys($raw));
    }

    /**
     * @return list<Field>
     */
    private function relationFields(Model $model): array
    {
        return array_slice($this->shape($model::class)->fields, count($this->columnFields($model)));
    }

    /**
     * @return list<Field>
     */
    private function describeColumns(Model $record): array
    {
        // The fields are kept for every record of the class, and this one can have had makeVisible() or other casts.
        $model = (new ($record::class))->setConnection($record->getConnectionName())->setTable($record->getTable());
        $settings = $this->settings($model);

        $left = array_diff(
            [$model->getKeyName(), $settings->markColumn(), ...$settings->ignored()],
            [null],
        );

        // Not usesTimestamps(), which says no inside withoutTimestamps().
        if ($model->timestamps) {
            $left = [...$left, $model->getCreatedAtColumn(), $model->getUpdatedAtColumn()];
        }

        $left = [...$left, self::deletedAtColumn($model), ...array_diff($model->getHidden(), $settings->included()), ...$this->computed($this->schema->connectionName($model), $model->getTable())];
        $fields = [];

        foreach ($this->schema->columns($this->schema->connectionName($model), $model->getTable()) as $column) {
            if (! in_array($column['name'], $left, true)) {
                $fields[] = $this->columnField($model, $column, $settings->rulesFor($column['name']));
            }
        }

        return $fields;
    }

    /**
     * The columns whose value the database works out from others. It accepts no write to them.
     *
     * @return list<string>
     */
    private function computed(string $connection, string $table): array
    {
        return array_column(array_filter($this->schema->columns($connection, $table), fn (array $column): bool => $column['generation'] !== null), 'name');
    }

    private function relationField(Model $model, RelationSettings $settings): Field
    {
        $name = $settings->name;
        $relation = RelationLists::resolve($model, $name);

        if ($settings->pairOn !== null && ! $relation instanceof HasMany && ! $relation instanceof MorphMany) {
            throw CannotDescribe::field($model::class, $name, 'only a has-many or morph-many relation can pair on columns');
        }

        if ($relation instanceof BelongsToMany) {
            $key = $relation->getRelatedPivotKeyName();
            $columns = [$key];
            $connection = $this->schema->connectionName($relation->getRelated());
            $left = [...$relation->withTimestamps ? [$relation->createdAt(), $relation->updatedAt()] : [], ...$this->computed($connection, $relation->getTable())];

            foreach ($relation->getPivotColumns() as $column) {
                if (! in_array($column, $left, true)) {
                    $columns[] = is_string($column) ? $column : throw CannotDescribe::field($model::class, $name, 'it selects a pivot column by an expression');
                }
            }

            $fields = $this->namedFields($model, $name, $relation->newPivot(), $connection, array_values(array_unique($columns)));

            return new Field($name, FieldType::RecordList, false, shape: new Shape($relation->getTable(), $fields, [$key]));
        }

        $related = $relation->getRelated();
        $deletedAt = self::deletedAtColumn($related);
        $deletedAt === null ? null : $this->columnOf($model, $name, $related, $this->schema->connectionName($related), $deletedAt);
        $link = [$relation->getForeignKeyName(), ...$relation instanceof MorphOneOrMany ? [$relation->getMorphType()] : []];
        $fields = array_values(array_filter($this->columnFields($related), fn (Field $field): bool => ! in_array($field->name, $link, true)));

        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            return new Field($name, FieldType::Record, true, shape: new Shape($related::class, $fields));
        }

        $key = $settings->pairOn ?? [$related->getKeyName()];

        if ($key === []) {
            throw CannotDescribe::field($model::class, $name, 'it names no column to pair on');
        }

        $missing = array_values(array_diff($key, array_map(fn (Field $field): string => $field->name, $fields)));
        $fields = [...$this->namedFields($model, $name, $related, $this->schema->connectionName($related), $missing), ...$fields];

        return new Field($name, FieldType::RecordList, false, shape: new Shape($related::class, $fields, $key));
    }

    /**
     * @param  list<string>  $names
     * @return list<Field>
     */
    private function namedFields(Model $model, string $relation, Model $row, string $connection, array $names): array
    {
        $rules = $row instanceof Pivot ? null : $this->settings($row);

        return array_map(fn (string $name): Field => $this->columnField(
            $row,
            $this->columnOf($model, $relation, $row, $connection, $name),
            $rules?->rulesFor($name) ?? [],
        ), $names);
    }

    /**
     * @return array{name: string, type: string, type_name: string, nullable: bool}
     */
    private function columnOf(Model $model, string $relation, Model $row, string $connection, string $name): array
    {
        return array_column($this->schema->columns($connection, $row->getTable()), null, 'name')[$name]
            ?? throw CannotDescribe::field($model::class, $relation, sprintf('%s has no column %s', $row->getTable(), $name));
    }

    /**
     * @param  array{name: string, type: string, type_name: string, nullable: bool}  $column
     * @param  list<Rule>  $rules
     */
    private function columnField(Model $model, array $column, array $rules): Field
    {
        $cast = $model->getCasts()[$column['name']] ?? null;
        $type = (is_string($cast) ? CastTypes::fieldType($cast) : null) ?? ColumnTypes::fieldType($column['type_name'], $column['type']);

        return new Field(
            $column['name'],
            $type,
            $column['nullable'],
            $rules,
            enum: $type === FieldType::Enum && is_string($cast) && is_a($cast, \BackedEnum::class, true) ? $cast : null,
        );
    }

    /**
     * @return class-string<Model>
     */
    private function classOf(object|string $subject): string
    {
        $class = is_object($subject) ? $subject::class : $subject;

        if (! is_a($class, Model::class, true) || ! $this->supports($class)) {
            throw CannotDescribe::noDescriber($class);
        }

        return $class;
    }
}
