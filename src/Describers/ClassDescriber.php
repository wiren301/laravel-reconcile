<?php

namespace IonDonos\Reconcile\Describers;

use BackedEnum;
use DateTimeInterface;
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
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

/** @internal */
final class ClassDescriber implements Describer, Rebuilds
{
    /** @var array<class-string, Shape> */
    private array $shapes = [];

    /** @var list<class-string> */
    private array $describing = [];

    private readonly DocTypes $docTypes;

    private readonly ObjectBuilder $builder;

    public function __construct(private readonly Sameness $sameness = new Sameness)
    {
        $this->docTypes = new DocTypes;
        $this->builder = new ObjectBuilder;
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
            // As JSON it would be what laravel-data outputs, which leaves out lazy and hidden values.
            if (DataProperties::reads($held)) {
                throw CannotDescribe::field($class->getName(), $name, sprintf('it holds %s, but not as a list like %s[]', $held, class_basename($held)));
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

        foreach ($shape->fields as $field) {
            $value = $this->given(StoredValue::of($subject, $shape->name, $field->name));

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
                default => $value,
            };
        }

        return new Snapshot($shape, $values, $subject, missing: $missing);
    }

    private function given(mixed $stored): mixed
    {
        while ($stored instanceof Lazy) {
            $stored = $stored->resolve();
        }

        return $stored;
    }

    private function recordSnapshot(Shape $parent, Field $field, mixed $value): ?Snapshot
    {
        if ($value === null) {
            return null;
        }

        if ($field->shape === null || ! $value instanceof $field->shape->name) {
            throw UnreadableValue::for($parent->name, $field->name, FieldType::Record, $value);
        }

        return $this->snapshotOf($field->shape, $value);
    }

    /**
     * @return list<mixed>
     */
    private function items(Shape $shape, Field $field, mixed $list): array
    {
        return array_values(ListValues::of($list) ?? throw UnreadableValue::for($shape->name, $field->name, $field->type, $list));
    }

    private function stored(Snapshot $snapshot, Field $field): mixed
    {
        return StoredValue::of($this->sourceOf($snapshot), $snapshot->shape->name, $field->name);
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
        $changed = [];

        foreach ($keep->shape->fields as $field) {
            $mine = array_values(array_filter($taken, fn (Change $change): bool => $change->segments[$depth] === $field->name));

            if ($mine !== []) {
                $changed[$field->name] = $this->rebuildField($field, $keep, $other, $mine, $depth);
            }
        }

        return $this->builder->build($keep->shape, $this->sourceOf($keep), $changed);
    }

    /**
     * @param  list<Change>  $mine
     */
    private function rebuildField(Field $field, Snapshot $keep, Snapshot $other, array $mine, int $depth): mixed
    {
        foreach ($mine as $change) {
            if (count($change->segments) === $depth + 1) {
                return $this->stored($other, $field);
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
        $added = [];

        foreach ($mine as $change) {
            $key = $change->segments[$depth + 1];

            if (! $key instanceof ItemKey) {
                throw CannotDescribe::field($keep->shape->name, $change->path(), 'a taken change in a list has no item key');
            }

            if (count($change->segments) === $depth + 2) {
                $added[] = $change->new;
            } else {
                $inside[$key->id()][] = $change;
            }
        }

        $otherById = [];

        foreach (Snapshot::listOf($other->value($field->name), $keep->shape->name, $field->name) as $snapshot) {
            $otherById[$this->idOf($itemShape, $snapshot, $keep, $field)] = $snapshot;
        }

        $items = [];

        foreach (Snapshot::listOf($keep->value($field->name), $keep->shape->name, $field->name) as $snapshot) {
            $id = $this->idOf($itemShape, $snapshot, $keep, $field);
            $items[] = isset($inside[$id], $otherById[$id])
                ? $this->build($snapshot, $otherById[$id], $inside[$id], $depth + 2)
                : $this->sourceOf($snapshot);
        }

        foreach (Snapshot::listOf($added, $keep->shape->name, $field->name) as $snapshot) {
            $items[] = $this->sourceOf($snapshot);
        }

        return $this->listLike($field, $keep, $other, $items);
    }

    /**
     * @param  list<Change>  $mine
     */
    private function rebuildValueList(Field $field, Snapshot $keep, Snapshot $other, array $mine, int $depth): mixed
    {
        $values = $this->items($keep->shape, $field, $keep->value($field->name));

        foreach ($mine as $change) {
            if ($change->kind !== ChangeKind::Added || count($change->segments) !== $depth + 2) {
                throw CannotDescribe::field($keep->shape->name, $change->path(), 'only an added value can be taken in a list of values');
            }

            $values[] = $change->new;
        }

        return $this->listLike($field, $keep, $other, $values);
    }

    /**
     * @param  list<mixed>  $items
     */
    private function listLike(Field $field, Snapshot $keep, Snapshot $other, array $items): mixed
    {
        $lists = [$this->given($this->stored($keep, $field)), $this->given($this->stored($other, $field))];

        foreach ($lists as $list) {
            if (array_filter(array_keys(ListValues::of($list) ?? []), is_string(...)) !== []) {
                throw CannotDescribe::field($keep->shape->name, $field->name, 'its items have text keys, which a new list would lose');
            }
        }

        return ListValues::like($keep->isMissing($field->name) ? $lists[1] : $lists[0], $items);
    }

    private function idOf(Shape $itemShape, Snapshot $item, Snapshot $parent, Field $field): string
    {
        return $this->sameness->itemKey($itemShape, $item, $parent->shape->name, $field->name)->id();
    }
}
