<?php

namespace IonDonos\Reconcile\Describers;

use ArrayObject;
use BackedEnum;
use DateTimeInterface;
use Error;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeKind;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\ItemKey;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Core\Rule;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\Integer;
use phpDocumentor\Reflection\Types\Object_;
use phpDocumentor\Reflection\Types\String_;
use ReflectionClass;
use ReflectionException;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;
use stdClass;
use Throwable;
use WeakMap;

/** @internal */
final class ClassDescriber implements Describer, Rebuilds
{
    /** @var array<class-string, Shape> */
    private array $shapes = [];

    /** @var array<class-string, array<string, string>> the type of each property */
    private array $types = [];

    /** @var list<class-string> */
    private array $describing = [];

    /** @var WeakMap<Snapshot, array<string, mixed>> what the lazy values of a snapshot gave, as they can run a query */
    private WeakMap $fetched;

    private readonly DocTypes $docTypes;

    private readonly ObjectBuilder $builder;

    public function __construct(private readonly Sameness $sameness = new Sameness)
    {
        $this->docTypes = new DocTypes;
        $this->builder = new ObjectBuilder;
        $this->fetched = new WeakMap;
    }

    public function supports(object|string $subject): bool
    {
        $class = is_object($subject) ? $subject::class : $subject;

        return class_exists($class) && ! is_a($class, Model::class, true);
    }

    public function shape(string $class): Shape
    {
        if (! class_exists($class)) {
            throw CannotDescribe::noDescriber($class);
        }

        if (isset($this->shapes[$class])) {
            return $this->shapes[$class];
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isEnum() || $reflection->isAbstract()) {
            throw CannotDescribe::class($class, $reflection->isEnum() ? 'an enum is a value, not a record' : 'an abstract class cannot be rebuilt');
        }

        $reader = $this->readerFor($class);
        $properties = $reader->properties($reflection);

        if ($properties === []) {
            // A describer is only asked for the objects that are compared, not for what they hold.
            throw CannotDescribe::class($class, sprintf('it has no %s to compare. Give it at least one, or register a describer for %s', $reader->needs(), $this->describing[0] ?? 'it'));
        }

        $fields = [];
        $key = [];

        $this->describing[] = $class;

        try {
            foreach ($properties as $property) {
                $fields[] = $field = $this->field($reflection, $property);
                $this->types[$class][$field->name] = $property->type;

                if ($property->property->getAttributes(Key::class) !== []) {
                    $this->guardKey($class, $field);
                    $key[] = $field->name;
                }
            }
        } finally {
            array_pop($this->describing);
        }

        return $this->shapes[$class] = new Shape($class, $fields, $key);
    }

    public function snapshot(object $subject): Snapshot
    {
        return $this->snapshotOf($this->shape($subject::class), $subject);
    }

    public function rebuild(MergePlan $plan): object
    {
        return $this->build($plan->keep, $plan->other, $plan->taken()->all(), 0);
    }

    private function readerFor(string $class): PropertyReader
    {
        return DataProperties::reads($class) ? new DataProperties($this->docTypes) : new PlainProperties($this->docTypes);
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private function field(ReflectionClass $class, ClassProperty $property): Field
    {
        $name = $property->property->getName();
        $nullable = $property->nullable;
        $typeName = $property->type;
        $rules = [];

        foreach ($property->property->getAttributes() as $attribute) {
            if (is_subclass_of($attribute->getName(), Rule::class) && ($rule = $attribute->newInstance()) instanceof Rule) {
                $rules[] = $rule;
            }
        }

        if (ListValues::isList($typeName)) {
            return $this->listOrJson($class, $property, $rules);
        }

        $scalar = match ($typeName) {
            'string' => FieldType::Text,
            'int' => FieldType::Integer,
            'float' => FieldType::Decimal,
            'bool' => FieldType::Boolean,
            default => null,
        };

        if ($scalar !== null) {
            return new Field($name, $scalar, $nullable, $rules);
        }

        if (enum_exists($typeName)) {
            if (! is_a($typeName, BackedEnum::class, true)) {
                throw CannotDescribe::field($class->getName(), $name, 'a pure enum has no stored value, use a backed enum');
            }

            return new Field($name, FieldType::Enum, $nullable, $rules, enum: $typeName);
        }

        if (is_a($typeName, DateTimeInterface::class, true)) {
            return new Field($name, FieldType::DateTime, $nullable, $rules);
        }

        if (! class_exists($typeName)) {
            throw CannotDescribe::field($class->getName(), $name, sprintf('the type %s is not supported', $typeName));
        }

        return new Field($name, FieldType::Record, $nullable, $rules, $this->nested($class, $name, $typeName));
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<Rule>  $rules
     */
    private function listOrJson(ReflectionClass $class, ClassProperty $property, array $rules): Field
    {
        $name = $property->property->getName();
        $nullable = $property->nullable;

        if ($property->documented === null) {
            throw CannotDescribe::field($class->getName(), $name, 'an array needs a doc comment such as list<Type> or array<string, mixed>');
        }

        $item = $this->docTypes->listItem($property->documented);

        if ($item === null) {
            return $this->json($class, $property, $rules);
        }

        $itemClass = $this->itemClass($class, $name, $item);

        if ($itemClass !== null) {
            if ($nullable) {
                throw CannotDescribe::field($class->getName(), $name, 'a list cannot be nullable');
            }

            $shape = $this->nested($class, $name, $itemClass);

            if ($shape->key === []) {
                throw CannotDescribe::field($class->getName(), $name, sprintf('its items, %s, need at least one #[Key] property', $itemClass));
            }

            return new Field($name, FieldType::RecordList, false, $rules, $shape);
        }

        $valueType = match (true) {
            $item instanceof String_ => FieldType::Text,
            $item instanceof Integer => FieldType::Integer,
            default => null,
        };

        if ($valueType === null) {
            return $this->json($class, $property, $rules);
        }

        if ($nullable) {
            throw CannotDescribe::field($class->getName(), $name, 'a list cannot be nullable');
        }

        return new Field($name, FieldType::ValueList, false, $rules, itemType: $valueType);
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<Rule>  $rules
     */
    private function json(ReflectionClass $class, ClassProperty $property, array $rules): Field
    {
        $name = $property->property->getName();

        foreach ($property->documented === null ? [] : $this->docTypes->classesIn($property->documented) as $held) {
            if (DataProperties::reads($held)) {
                throw $this->notAsList($class->getName(), $name, $held);
            }
        }

        return new Field($name, FieldType::Json, $property->nullable, $rules);
    }

    /**
     * @param  ReflectionClass<object>  $parent
     * @return class-string|null
     */
    private function itemClass(ReflectionClass $parent, string $property, Type $item): ?string
    {
        if (! $item instanceof Object_ || $item->getFqsen() === null) {
            return null;
        }

        $class = ltrim((string) $item->getFqsen(), '\\');

        if (class_exists($class)) {
            return enum_exists($class) ? null : $class;
        }

        $isKnown = interface_exists($class) || trait_exists($class) || $this->docTypes->isOtherType($class, $parent);

        return $isKnown ? null : throw CannotDescribe::field($parent->getName(), $property, sprintf('its doc comment names %s, which is no class. Check the spelling and the use statement', $class));
    }

    /**
     * @param  ReflectionClass<object>  $parent
     */
    private function nested(ReflectionClass $parent, string $property, string $class): Shape
    {
        if (in_array($class, $this->describing, true)) {
            throw CannotDescribe::field($parent->getName(), $property, sprintf('it refers back to %s, which cannot be described', $class));
        }

        return $this->shape($class);
    }

    private function guardKey(string $class, Field $field): void
    {
        if ($field->nullable) {
            throw CannotDescribe::field($class, $field->name, 'a #[Key] property cannot be nullable');
        }

        if (! in_array($field->type, [FieldType::Integer, FieldType::Text, FieldType::Enum], true)) {
            throw CannotDescribe::field($class, $field->name, 'a #[Key] property must be an int, a string or a backed enum');
        }
    }

    private function snapshotOf(Shape $shape, object $subject): Snapshot
    {
        $values = [];
        $missing = [];
        $fetched = [];

        foreach ($shape->fields as $field) {
            $value = PropertyValue::of($subject, $shape->name, $field->name);

            if ($value instanceof Lazy) {
                $value = $fetched[$field->name] = $this->fetch($shape, $field, $value);
            }

            if ($value instanceof Optional) {
                $missing[] = $field->name;

                continue;
            }

            $values[$field->name] = match ($field->type) {
                FieldType::Record => $this->recordSnapshot($shape, $field, $value),
                FieldType::RecordList => array_map(
                    fn (mixed $item): Snapshot => $this->recordSnapshot($shape, $field, $item) ?? throw UnreadableValue::nullNotAllowed($shape->name, $field->name),
                    $this->items($shape, $field, $value),
                ),
                FieldType::ValueList => $this->items($shape, $field, $value),
                FieldType::Json => $this->whole($shape, $field, $value),
                default => $value,
            };
        }

        $snapshot = new Snapshot($shape, $values, $subject, missing: $missing);
        $this->fetched[$snapshot] = $fetched;

        return $snapshot;
    }

    private function fetch(Shape $shape, Field $field, Lazy $value): mixed
    {
        while ($value instanceof Lazy) {
            try {
                $value = $value->resolve();
            } catch (Throwable $reason) {
                throw UnreadableValue::notFetched($shape->name, $field->name, $reason);
            }
        }

        return $value;
    }

    private function whole(Shape $shape, Field $field, mixed $value): mixed
    {
        $held = $this->dataIn($value);

        return $held === null ? $value : throw $this->notAsList($shape->name, $field->name, $held::class);
    }

    private function dataIn(mixed $value): ?object
    {
        if ($value instanceof BaseData) {
            return $value;
        }

        foreach ($value instanceof stdClass || $value instanceof ArrayObject ? (array) $value : ListValues::of($value) ?? [] as $item) {
            $held = $this->dataIn($item);

            if ($held !== null) {
                return $held;
            }
        }

        return null;
    }

    private function notAsList(string $class, string $name, string $held): CannotDescribe
    {
        // As JSON it would be what laravel-data outputs, which leaves out lazy and hidden values.
        return CannotDescribe::field($class, $name, sprintf('it holds %s, but not as a list like %s[]', $held, class_basename($held)));
    }

    private function recordSnapshot(Shape $parent, Field $field, mixed $value): ?Snapshot
    {
        if ($value === null) {
            return null;
        }

        if ($field->shape === null || ! $value instanceof $field->shape->name) {
            throw UnreadableValue::for($parent->name, $field->name, FieldType::Record, $value);
        }

        return $this->snapshotOf($this->shapeOf($value, $field->shape), $value);
    }

    /**
     * The shape of the class of the object, which can have more to compare than the declared one it extends.
     */
    private function shapeOf(object $value, Shape $declared): Shape
    {
        if ($value::class === $declared->name) {
            return $declared;
        }

        try {
            return $this->shape($value::class);
        } catch (CannotDescribe $reason) {
            $known = array_map(fn (Field $field): string => $field->name, $declared->fields);

            return array_diff(array_keys(get_object_vars($value)), $known) === [] ? $declared : throw $reason;
        }
    }

    /**
     * @return list<mixed>
     */
    private function items(Shape $shape, Field $field, mixed $list): array
    {
        $items = ListValues::of($list) ?? throw UnreadableValue::for($shape->name, $field->name, $field->type, $list);

        return array_filter(array_keys($items), is_string(...)) === [] ? array_values($items) : throw UnreadableValue::textKeys($shape->name, $field->name);
    }

    private function listOf(Snapshot $snapshot, Field $field): mixed
    {
        return $this->fetched[$snapshot][$field->name] ?? PropertyValue::of($this->sourceOf($snapshot), $snapshot->shape->name, $field->name);
    }

    private function sourceOf(Snapshot $snapshot): object
    {
        return $snapshot->source ?? throw CannotDescribe::field($snapshot->shape->name, '(source)', 'the snapshot carries no object to read stored values from');
    }

    /**
     * @param  list<Change>  $taken
     */
    private function build(Snapshot $keep, Snapshot $other, array $taken, int $depth): object
    {
        $source = $this->sourceOf($keep);
        $changed = [];

        try {
            foreach ($keep->shape->fields as $field) {
                $mine = array_values(array_filter($taken, fn (Change $change): bool => $change->segments[$depth] === $field->name));

                if ($mine !== []) {
                    $changed[$field->name] = $this->rebuildField($field, $keep, $other, $mine, $depth);
                }
            }

            return $this->builder->build($keep->shape, $source, $changed);
        } catch (Error|ReflectionException $reason) {
            throw CannotDescribe::notBuilt($source::class, $reason);
        }
    }

    /**
     * @param  list<Change>  $mine
     */
    private function rebuildField(Field $field, Snapshot $keep, Snapshot $other, array $mine, int $depth): mixed
    {
        foreach ($mine as $change) {
            if (count($change->segments) === $depth + 1) {
                return PropertyValue::raw($this->sourceOf($other), $other->shape->name, $field->name);
            }
        }

        $keepValue = $keep->value($field->name);
        $otherValue = $other->value($field->name);

        return match (true) {
            $field->type === FieldType::Record && $keepValue instanceof Snapshot && $otherValue instanceof Snapshot => $this->build($keepValue, $otherValue, $mine, $depth + 1),
            $field->type === FieldType::RecordList => $this->rebuildRecordList($field, $keep, $other, $mine, $depth),
            $field->type === FieldType::ValueList => $this->rebuildValueList($field, $keep, $other, $mine, $depth),
            default => throw CannotDescribe::field($keep->shape->name, $mine[0]->path(), 'a taken change cannot be applied to it'),
        };
    }

    /**
     * @param  list<Change>  $mine
     */
    private function rebuildRecordList(Field $field, Snapshot $keep, Snapshot $other, array $mine, int $depth): mixed
    {
        $itemShape = $field->shape ?? throw CannotDescribe::field($keep->shape->name, $field->name, 'it has no item shape');
        $inside = [];
        $whole = [];

        foreach ($mine as $change) {
            $key = $change->segments[$depth + 1];

            if (! $key instanceof ItemKey) {
                throw CannotDescribe::field($keep->shape->name, $change->path(), 'a taken change in a list has no item key');
            }

            if (count($change->segments) === $depth + 2) {
                $whole[$key->id()] = $change->new;
            } else {
                $inside[$key->id()][] = $change;
            }
        }

        Snapshot::listOf($whole, $keep->shape->name, $field->name);
        $snapshots = Snapshot::listOf($keep->value($field->name), $keep->shape->name, $field->name);
        $numbers = array_keys(ListValues::of($this->listOf($keep, $field)) ?? []);
        $others = ListValues::of($this->listOf($other, $field)) ?? [];
        $otherById = [];
        $positions = [];

        foreach (Snapshot::listOf($other->value($field->name), $keep->shape->name, $field->name) as $position => $snapshot) {
            $id = $this->idOf($itemShape, $snapshot, $keep, $field);
            $otherById[$id] = $snapshot;
            $positions[$id] = $position;
        }

        if (array_diff_key($whole + $inside, $otherById) !== []) {
            throw CannotDescribe::field($keep->shape->name, $field->name, 'a taken item is not in the other list');
        }

        $items = [];

        foreach ($snapshots as $position => $snapshot) {
            $id = $this->idOf($itemShape, $snapshot, $keep, $field);
            $items[$numbers[$position]] = match (true) {
                isset($whole[$id]) => $this->sourceOf($otherById[$id]),
                isset($inside[$id]) => $this->build($snapshot, $otherById[$id], $inside[$id], $depth + 2),
                default => $this->sourceOf($snapshot),
            };
            unset($whole[$id]);
        }

        return $this->newList($field, $keep, ListValues::add($items, $others, array_values(array_intersect_key($positions, $whole))));
    }

    /**
     * @param  list<Change>  $mine
     */
    private function rebuildValueList(Field $field, Snapshot $keep, Snapshot $other, array $mine, int $depth): mixed
    {
        $added = [];

        foreach ($mine as $change) {
            if ($change->kind !== ChangeKind::Added || count($change->segments) !== $depth + 2) {
                throw CannotDescribe::field($keep->shape->name, $change->path(), 'only an added value can be taken in a list of values');
            }

            $added[] = $change->new;
        }

        $values = $this->items($keep->shape, $field, $keep->value($field->name) ?? []);
        $kept = array_combine(array_keys(ListValues::of($this->listOf($keep, $field)) ?? []), $values);
        $others = ListValues::of($this->listOf($other, $field)) ?? [];
        $positions = array_keys(array_filter($this->items($other->shape, $field, $other->value($field->name)), fn (mixed $value): bool => in_array($value, $added, true)));

        return $this->newList($field, $keep, ListValues::add($kept, $others, $positions));
    }

    /**
     * @param  array<array-key, mixed>  $items
     */
    private function newList(Field $field, Snapshot $keep, array $items): mixed
    {
        $class = $keep->shape->name;
        $list = ListValues::make($this->types[$class][$field->name] ?? 'array', $field->shape->name ?? '', $this->listOf($keep, $field), $items);

        return ListValues::of($list) === $items ? $list : throw CannotDescribe::field($class, $field->name, 'a new list does not get the items it is built with');
    }

    private function idOf(Shape $itemShape, Snapshot $item, Snapshot $parent, Field $field): string
    {
        return $this->sameness->itemKey($itemShape, $item, $parent->shape->name, $field->name)->id();
    }
}
