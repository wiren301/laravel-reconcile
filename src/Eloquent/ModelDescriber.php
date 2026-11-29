<?php

namespace IonDonos\Reconcile\Eloquent;

use Closure;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\Describer;
use IonDonos\Reconcile\Describers\SnapshotsPairs;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use ReflectionClass;

final class ModelDescriber implements Describer, SnapshotsPairs
{
    /** @var array<class-string<Model>, Shape> */
    private array $shapes = [];

    /** @var array<class-string<Model>, Reconciliation> */
    private array $settings = [];

    public function __construct(private readonly SchemaCache $schema) {}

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

        if (method_exists($instance, 'reconcile')) {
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

    public function snapshot(object $subject): Snapshot
    {
        if (! $subject instanceof Model) {
            throw CannotDescribe::noDescriber($subject::class);
        }

        $shape = $this->shape($subject::class);
        $attributes = $subject->getAttributes();
        $casts = $subject->getCasts();
        $values = [];

        foreach ($shape->fields as $field) {
            $raw = $attributes[$field->name] ?? null;
            $cast = $casts[$field->name] ?? null;

            $values[$field->name] = $raw !== null && is_string($cast) && CastTypes::fieldType($cast) !== null
                ? $this->cast($subject, $field->name, $raw)
                : $raw;
        }

        return new Snapshot($shape, $values, $subject);
    }

    public function snapshotPair(object $a, object $b): array
    {
        return [$this->snapshot($a), $this->snapshot($b)];
    }

    private function describe(Model $model): Shape
    {
        $settings = $this->settings($model);
        $connection = $this->schema->connectionName($model);
        $casts = $model->getCasts();

        $left = array_diff(
            [$model->getKeyName(), $settings->markColumn(), ...$settings->ignored()],
            [null],
        );

        if ($model->usesTimestamps()) {
            $left = [...$left, $model->getCreatedAtColumn(), $model->getUpdatedAtColumn()];
        }

        if (method_exists($model, 'getDeletedAtColumn')) {
            $left[] = $model->getDeletedAtColumn();
        }

        $left = [...$left, ...array_diff($model->getHidden(), $settings->included())];
        $fields = [];

        foreach ($this->schema->columns($connection, $model->getTable()) as $column) {
            $name = $column['name'];

            if (in_array($name, $left, true)) {
                continue;
            }

            $cast = $casts[$name] ?? null;
            $castType = is_string($cast) ? CastTypes::fieldType($cast) : null;
            $type = $castType ?? ColumnTypes::fieldType($column['type_name'], $column['type']);

            $fields[] = new Field(
                $name,
                $type,
                $column['nullable'],
                $settings->rulesFor($name),
                enum: $type === FieldType::Enum && is_string($cast) && is_a($cast, \BackedEnum::class, true) ? $cast : null,
            );
        }

        return new Shape($model::class, $fields);
    }

    private function cast(Model $model, string $column, mixed $raw): mixed
    {
        return Closure::bind(fn (): mixed => $this->castAttribute($column, $raw), $model, Model::class)();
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
