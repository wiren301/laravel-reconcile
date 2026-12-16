<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use ReflectionClass;
use ReflectionProperty;

/** @internal */
final class StoredValue
{
    /**
     * @param  string  $class  the class it is described as, which the object can extend
     */
    public static function of(object $subject, string $class, string $name): mixed
    {
        $property = self::find($subject, $class, $name) ?? throw CannotDescribe::field($subject::class, $name, 'it has no such property');

        return $property->isInitialized($subject) ? $property->getValue($subject) : throw UnreadableValue::notSet($subject::class, $name);
    }

    public static function find(object $subject, string $class, string $name): ?ReflectionProperty
    {
        // A class doesn't know the private properties of the one it extends.
        $described = class_exists($class) && $subject instanceof $class ? self::property(new ReflectionClass($class), $name) : null;

        return $described ?? self::property(new ReflectionClass($subject), $name);
    }

    /**
     * A private property is only known to the class that declares it, and a promoted one comes with the constructor.
     *
     * @param  ReflectionClass<object>  $class
     */
    public static function property(ReflectionClass $class, string $name): ?ReflectionProperty
    {
        $constructing = $class->getConstructor()?->getDeclaringClass();

        if ($constructing?->hasProperty($name) === true && $constructing->getProperty($name)->isPrivate()) {
            return $constructing->getProperty($name);
        }

        return $class->hasProperty($name) ? $class->getProperty($name) : null;
    }
}
