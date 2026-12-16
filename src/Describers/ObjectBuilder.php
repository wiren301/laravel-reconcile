<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use ReflectionClass;
use ReflectionProperty;

/** @internal */
final class ObjectBuilder
{
    /**
     * A new object like the kept one, with some values changed.
     *
     * @param  Shape  $shape  of the class it is described as, which the object can extend
     * @param  array<string, mixed>  $changed
     */
    public function build(Shape $shape, object $kept, array $changed): object
    {
        $class = new ReflectionClass($kept);
        $value = fn (string $name): mixed => array_key_exists($name, $changed) ? $changed[$name] : PropertyValue::raw($kept, $shape->name, $name);
        $arguments = [];
        $promoted = [];

        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();

            if (PropertyValue::find($kept, $shape->name, $name) === null) {
                throw CannotDescribe::field($class->getName(), $name, 'its constructor asks for it, but it is not a property');
            }

            $arguments[$name] = $value($name);

            if ($parameter->isPromoted()) {
                $promoted[] = $name;
            }
        }

        $built = $class->newInstanceArgs($arguments);

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();

            if (! in_array($name, $promoted, true) && $this->canBeSet($property) && $property->isInitialized($kept)) {
                PropertyValue::setRaw($built, $property, $value($name));
            }
        }

        foreach (array_unique([...array_keys($arguments), ...array_map(fn (Field $field): string => $field->name, $shape->fields)]) as $name) {
            if (! $this->isSame(PropertyValue::raw($built, $shape->name, $name), $value($name))) {
                throw CannotDescribe::field($class->getName(), $name, 'a new object does not get the value it is built with');
            }
        }

        return $built;
    }

    private function canBeSet(ReflectionProperty $property): bool
    {
        return ! $property->isStatic() && ! $property->isReadOnly() && ! DataProperties::isWorkedOut($property);
    }

    /**
     * A constructor may make a new object of what it gets, as long as that object is equal.
     */
    private function isSame(mixed $a, mixed $b): bool
    {
        return match (true) {
            $a === $b => true,
            is_array($a) && is_array($b) => array_keys($a) === array_keys($b) && ! in_array(false, array_map($this->isSame(...), $a, $b), true),
            is_object($a) && is_object($b) => $a == $b,
            default => false,
        };
    }
}
