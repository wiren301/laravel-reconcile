<?php

namespace IonDonos\Reconcile\Describers;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use phpDocumentor\Reflection\Fqsen;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\Array_;
use phpDocumentor\Reflection\Types\Object_;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

/**
 * Reads a class of spatie/laravel-data, and is only used when that is installed.
 *
 * @internal
 */
final readonly class DataProperties implements PropertyReader
{
    public function __construct(private DocTypes $docTypes) {}

    public static function reads(string $class): bool
    {
        return is_a($class, BaseData::class, true);
    }

    public function needs(): string
    {
        return 'public property';
    }

    public function properties(ReflectionClass $class): array
    {
        $parameters = array_map(
            fn (ReflectionParameter $parameter): string => $parameter->getName(),
            $class->getConstructor()?->getParameters() ?? [],
        );

        foreach ($parameters as $name) {
            if (StoredValue::property($class, $name) === null) {
                throw CannotDescribe::field($class->getName(), $name, 'its constructor asks for it, but it is not a property');
            }
        }

        $properties = [];

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || ! $this->isCompared($class, $property)) {
                continue;
            }

            if ($property->isReadOnly() && ! in_array($property->getName(), $parameters, true)) {
                throw CannotDescribe::field($class->getName(), $property->getName(), 'it is readonly and not in the constructor, so a merge cannot set it. Add #[Computed] when the class works it out');
            }

            $properties[] = $this->property($class, $property);
        }

        return $properties;
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private function isCompared(ReflectionClass $class, ReflectionProperty $property): bool
    {
        $isLeftOut = $property->getAttributes(Hidden::class) !== [] || self::isWorkedOut($property);

        if ($isLeftOut && $property->getAttributes(Key::class) !== []) {
            throw CannotDescribe::field($class->getName(), $property->getName(), 'a #[Key] property cannot be hidden or computed');
        }

        return ! $isLeftOut;
    }

    /**
     * Whether the class makes the value itself, so that it can't be set.
     */
    public static function isWorkedOut(ReflectionProperty $property): bool
    {
        return $property->getAttributes(Computed::class) !== [] || (PHP_VERSION_ID >= 80400 && $property->isVirtual());
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private function property(ReflectionClass $class, ReflectionProperty $property): ClassProperty
    {
        $type = $property->getType();
        $types = $this->names($type);
        $wrappers = array_filter($types, self::isWrapper(...));
        $own = array_values(array_diff($types, $wrappers, ['null']));

        if (count($own) !== 1 || $own[0] === 'mixed') {
            throw CannotDescribe::field($class->getName(), $property->getName(), 'it has to have one type next to null, Optional and Lazy');
        }

        if ($wrappers !== [] && $property->getAttributes(Key::class) !== []) {
            throw CannotDescribe::field($class->getName(), $property->getName(), 'a #[Key] property cannot be Optional or Lazy');
        }

        if ($this->isPage($own[0])) {
            throw CannotDescribe::field($class->getName(), $property->getName(), 'it holds one page of a list, which says nothing about the other pages');
        }

        $isList = ListValues::isList($own[0]);
        // The type of a lazy value doesn't say that it can give null.
        $canGiveNull = ! $isList && array_filter($wrappers, fn (string $wrapper): bool => is_a($wrapper, Lazy::class, true)) !== [];

        return new ClassProperty(
            $property,
            $own[0],
            $canGiveNull || $type?->allowsNull() === true,
            $isList ? $this->documented($class, $property) : null,
        );
    }

    /**
     * @return list<string> empty for a type that isn't a name or a choice of names
     */
    private function names(?ReflectionType $type): array
    {
        $names = [];

        foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $part) {
            if (! $part instanceof ReflectionNamedType) {
                return [];
            }

            $names[] = $part->getName();
        }

        return $names;
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private function documented(ReflectionClass $class, ReflectionProperty $property): ?Type
    {
        $attribute = $property->getAttributes(DataCollectionOf::class)[0] ?? null;

        return $attribute === null
            ? $this->docTypes->documented($property, $class)
            : new Array_(new Object_(new Fqsen('\\'.ltrim($attribute->newInstance()->class, '\\'))));
    }

    private function isPage(string $type): bool
    {
        return is_a($type, Paginator::class, true)
            || is_a($type, CursorPaginator::class, true)
            || (is_a($type, BaseDataCollectable::class, true) && ! is_a($type, DataCollection::class, true));
    }

    /**
     * Whether a type only says how the value is given, and not what it is.
     */
    public static function isWrapper(string $type): bool
    {
        return is_a($type, Optional::class, true) || is_a($type, Lazy::class, true);
    }
}
