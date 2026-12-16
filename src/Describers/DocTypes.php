<?php

namespace IonDonos\Reconcile\Describers;

use phpDocumentor\Reflection\DocBlock\Tags\Param;
use phpDocumentor\Reflection\DocBlock\Tags\Var_;
use phpDocumentor\Reflection\DocBlockFactory;
use phpDocumentor\Reflection\PseudoTypes\Generic;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\AbstractList;
use phpDocumentor\Reflection\Types\Compound;
use phpDocumentor\Reflection\Types\ContextFactory;
use phpDocumentor\Reflection\Types\Integer;
use phpDocumentor\Reflection\Types\Null_;
use ReflectionClass;
use ReflectionProperty;

/** @internal */
final class DocTypes
{
    /** Words that PHPStan knows as a type and that are read here as the name of a class. */
    private const TYPE_WORDS = ['number', 'empty', 'noreturn', '__stringandstringable'];

    /**
     * The documented type of a property: `@var` on it, else `@param` on the constructor.
     *
     * @param  ReflectionClass<object>  $class
     */
    public function documented(ReflectionProperty $property, ReflectionClass $class): ?Type
    {
        $factory = DocBlockFactory::createInstance();
        $comment = $property->getDocComment();

        if ($comment !== false) {
            $context = (new ContextFactory)->createFromReflector($property->getDeclaringClass());

            foreach ($factory->create($comment, $context)->getTagsByName('var') as $tag) {
                if ($tag instanceof Var_ && (in_array($tag->getVariableName(), [null, ''], true) || $tag->getVariableName() === $property->getName())) {
                    return $tag->getType();
                }
            }
        }

        $constructor = $class->getConstructor();
        $comment = $constructor?->getDocComment() ?? false;

        if ($constructor === null || $comment === false) {
            return null;
        }

        $context = (new ContextFactory)->createFromReflector($constructor->getDeclaringClass());

        foreach ($factory->create($comment, $context)->getTagsByName('param') as $tag) {
            if ($tag instanceof Param && $tag->getVariableName() === $property->getName()) {
                return $tag->getType();
            }
        }

        return null;
    }

    /**
     * The item type when the documented type is a list: `list<T>`, `T[]`, `array<int, T>` or `Collection<int, T>`.
     */
    public function listItem(?Type $type): ?Type
    {
        if ($type instanceof Compound) {
            $others = array_values(array_filter(iterator_to_array($type), fn (Type $part): bool => ! $part instanceof Null_));
            $type = count($others) === 1 ? $others[0] : null;
        }

        if ($type instanceof AbstractList) {
            $key = $type->getOriginalKeyType();

            return $key === null || $key instanceof Integer ? $type->getValueType() : null;
        }

        if ($type instanceof Generic) {
            $types = $type->getTypes();

            return match (count($types)) {
                1 => $types[0],
                2 => $types[0] instanceof Integer ? $types[1] : null,
                default => null,
            };
        }

        return null;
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
