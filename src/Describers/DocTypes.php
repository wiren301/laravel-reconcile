<?php

namespace IonDonos\Reconcile\Describers;

use phpDocumentor\Reflection\DocBlock\Tags\Param;
use phpDocumentor\Reflection\DocBlock\Tags\Property;
use phpDocumentor\Reflection\DocBlock\Tags\Var_;
use phpDocumentor\Reflection\DocBlockFactory;
use phpDocumentor\Reflection\PseudoTypes\Generic;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\AbstractList;
use phpDocumentor\Reflection\Types\Compound;
use phpDocumentor\Reflection\Types\ContextFactory;
use phpDocumentor\Reflection\Types\Integer;
use phpDocumentor\Reflection\Types\Null_;
use phpDocumentor\Reflection\Types\Nullable;
use phpDocumentor\Reflection\Types\Object_;
use ReflectionClass;
use ReflectionProperty;

/** @internal */
final class DocTypes
{
    /** Words that PHPStan knows as a type and that are read here as the name of a class. */
    private const TYPE_WORDS = ['number', 'empty', 'noreturn', '__stringandstringable'];

    /**
     * The documented type of a property: `@var` on it, else `@param` on the constructor, else `@property` on the class.
     *
     * @param  ReflectionClass<object>  $class
     */
    public function documented(ReflectionProperty $property, ReflectionClass $class): ?Type
    {
        $name = $property->getName();
        $places = [
            ['var', $property, $this->writtenIn($property->getDeclaringClass(), $property)],
            ['param', $class->getConstructor(), $class->getConstructor()],
            ['property', $class, $class],
            ['property', $property->getDeclaringClass(), $property->getDeclaringClass()],
        ];

        foreach ($places as [$tagName, $place, $namespace]) {
            $comment = $place?->getDocComment() ?? false;

            if ($comment === false || $namespace === null) {
                continue;
            }

            foreach (DocBlockFactory::createInstance()->create($comment, (new ContextFactory)->createFromReflector($namespace))->getTagsByName($tagName) as $tag) {
                if ($tag instanceof Var_ || (($tag instanceof Param || $tag instanceof Property) && $tag->getVariableName() === $name)) {
                    return $tag->getType();
                }
            }
        }

        return null;
    }

    /**
     * PHP says that a class declares the properties of its traits, but the names in a doc comment are those of the trait.
     *
     * @param  ReflectionClass<object>  $class
     * @return ReflectionClass<object>
     */
    private function writtenIn(ReflectionClass $class, ReflectionProperty $property): ReflectionClass
    {
        foreach ($class->getTraits() as $trait) {
            if ($trait->hasProperty($property->getName())) {
                return $this->writtenIn($trait, $property);
            }
        }

        return $class;
    }

    /**
     * The item type when the documented type is a list: `list<T>`, `array<int, T>` or `Collection<int, T>`. Without a type
     * for the key, as in `T[]`, it is one when it holds objects, as the keys of `string[]` can mean something.
     */
    public function listItem(?Type $type): ?Type
    {
        if ($type instanceof Compound) {
            $others = array_filter(iterator_to_array($type), fn (Type $part): bool => ! $part instanceof Null_ && ! $this->isWrapper($part));
            $items = array_map($this->listItem(...), array_values($others));

            return count(array_unique(array_map(strval(...), $items))) === 1 ? $items[0] : null;
        }

        [$key, $item] = match (true) {
            $type instanceof AbstractList => [$type->getOriginalKeyType(), $type->getValueType()],
            $type instanceof Generic && count($type->getTypes()) === 1 => [null, $type->getTypes()[0]],
            $type instanceof Generic && count($type->getTypes()) === 2 => $type->getTypes(),
            default => [null, null],
        };

        return $key instanceof Integer || ($key === null && $item instanceof Object_) ? $item : null;
    }

    /**
     * Also the ones deep inside the type.
     *
     * @return list<string>
     */
    public function classesIn(Type $type): array
    {
        $inner = match (true) {
            $type instanceof Compound => iterator_to_array($type),
            $type instanceof Generic => $type->getTypes(),
            $type instanceof AbstractList => [$type->getValueType()],
            $type instanceof Nullable => [$type->getActualType()],
            default => [],
        };
        $name = $type instanceof Object_ && $type->getFqsen() !== null ? [ltrim((string) $type->getFqsen(), '\\')] : [];

        return [...$name, ...array_merge(...array_map($this->classesIn(...), array_values($inner)))];
    }

    private function isWrapper(Type $type): bool
    {
        return $type instanceof Object_ && DataProperties::isWrapper(ltrim((string) $type->getFqsen(), '\\'));
    }

    /**
     * Whether a name in the doc comment of a property stands for something else than a class: a template or an alias
     * that is declared there, or a word of PHPStan's.
     *
     * @param  ReflectionClass<object>  $class
     */
    public function isOtherType(string $name, ReflectionClass $class): bool
    {
        $constructor = $class->getConstructor();
        $class = $constructor?->getDeclaringClass() ?? $class;
        $namespace = $class->inNamespace() ? $class->getNamespaceName().'\\' : '';

        // Such a name has no namespace, so it was read as a class next to this one.
        if (! str_starts_with($name, $namespace)) {
            return false;
        }

        $docs = $class->getDocComment()."\n".$constructor?->getDocComment();
        preg_match_all('/@(?:(?:phpstan-|psalm-)?template(?:-covariant|-contravariant)?|(?:phpstan|psalm)-type)\s+([\w\x80-\xff]+)/', $docs, $declared);
        preg_match_all('/@(?:phpstan|psalm)-import-type\s+([\w\x80-\xff]+)(?:\s+from\s+\S+\s+as\s+([\w\x80-\xff]+))?/', $docs, $imported, PREG_SET_ORDER);
        $names = [...self::TYPE_WORDS, ...$declared[1], ...array_map(fn (array $type): string => $type[2] ?? $type[1], $imported)];

        return in_array(substr($name, strlen($namespace)), $names, true);
    }
}
