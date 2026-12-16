<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Exceptions\CannotDescribe;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;

/** @internal */
final readonly class PlainProperties implements PropertyReader
{
    public function __construct(private DocTypes $docTypes) {}

    public function needs(): string
    {
        return 'promoted constructor property';
    }

    public function properties(ReflectionClass $class): array
    {
        $parameters = $class->getConstructor()?->getParameters() ?? [];
        $promoted = array_map(
            fn (ReflectionParameter $parameter): string => $parameter->getName(),
            array_filter($parameters, fn (ReflectionParameter $parameter): bool => $this->promoted($class, $parameter) !== null),
        );

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && ! in_array($property->getName(), $promoted, true)) {
                throw CannotDescribe::field($class->getName(), $property->getName(), 'it is a public property that is not a promoted constructor property');
            }
        }

        return $promoted === [] ? [] : array_map(fn (ReflectionParameter $parameter): ClassProperty => $this->property($class, $parameter), $parameters);
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private function property(ReflectionClass $class, ReflectionParameter $parameter): ClassProperty
    {
        $name = $parameter->getName();
        $property = $this->promoted($class, $parameter) ?? throw CannotDescribe::field($class->getName(), $name, 'it is not a promoted constructor property');
        $type = $property->getType();

        if (! $type instanceof ReflectionNamedType || $type->getName() === 'mixed') {
            throw CannotDescribe::field($class->getName(), $name, 'its type must be a single named type, not a union, intersection or mixed');
        }

        $documented = ListValues::isList($type->getName()) ? $this->docTypes->documented($property, $class) : null;

        return new ClassProperty($property, $type->getName(), $type->allowsNull(), $documented);
    }

    /**
     * The property that the parameter sets. A subclass can have its own version of one that is promoted in its parent, or
     * its own constructor for it.
     *
     * @param  ReflectionClass<object>  $class
     */
    private function promoted(ReflectionClass $class, ReflectionParameter $parameter): ?ReflectionProperty
    {
        $property = PropertyValue::property($class, $parameter->getName());

        return $parameter->isPromoted() || $property?->isPromoted() === true ? $property : null;
    }
}
