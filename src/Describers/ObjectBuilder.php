<?php

namespace IonDonos\Reconcile\Describers;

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
        $value = fn (string $name): mixed => array_key_exists($name, $changed) ? $changed[$name] : StoredValue::of($kept, $shape->name, $name);
        $arguments = [];
        $promoted = [];

        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();

            if (StoredValue::find($kept, $shape->name, $name) === null) {
                throw CannotDescribe::field($class->getName(), $name, 'its constructor asks for it, but it is not a property');
            }

            $arguments[$name] = $value($name);

            if ($parameter->isPromoted()) {
                $promoted[] = $name;
            }
        }

        $built = $class->newInstanceArgs($arguments);

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! in_array($property->getName(), $promoted, true) && $this->canBeSet($property) && $property->isInitialized($kept)) {
                $property->setValue($built, $value($property->getName()));
            }
        }

        foreach ($shape->fields as $field) {
            if (! in_array($field->name, $promoted, true) && StoredValue::of($built, $shape->name, $field->name) !== $value($field->name)) {
                throw CannotDescribe::field($class->getName(), $field->name, 'a new object does not get the value it is built with');
            }
        }

        return $built;
    }

    private function canBeSet(ReflectionProperty $property): bool
    {
        return ! $property->isStatic() && ! $property->isReadOnly() && ! DataProperties::isWorkedOut($property);
    }
}
