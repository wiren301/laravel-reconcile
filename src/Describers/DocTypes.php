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
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

final class DocTypes
{
    /**
     * The documented type of a promoted parameter: `@var` on it, else `@param` on the constructor.
     */
    public function documented(ReflectionParameter $parameter, ReflectionProperty $property, ReflectionMethod $constructor): ?Type
    {
        $factory = DocBlockFactory::createInstance();
        $comment = $property->getDocComment();

        if ($comment !== false) {
            $context = (new ContextFactory)->createFromReflector($property->getDeclaringClass());

            foreach ($factory->create($comment, $context)->getTagsByName('var') as $tag) {
                if ($tag instanceof Var_ && (in_array($tag->getVariableName(), [null, ''], true) || $tag->getVariableName() === $parameter->getName())) {
                    return $tag->getType();
                }
            }
        }

        $comment = $constructor->getDocComment();

        if ($comment === false) {
            return null;
        }

        $context = (new ContextFactory)->createFromReflector($constructor->getDeclaringClass());

        foreach ($factory->create($comment, $context)->getTagsByName('param') as $tag) {
            if ($tag instanceof Param && $tag->getVariableName() === $parameter->getName()) {
                return $tag->getType();
            }
        }

        return null;
    }

    /**
     * The item type when the documented type is a list: `list<T>`, `array<int, T>` or `Collection<int, T>`.
     */
    public function listItem(?Type $type): ?Type
    {
        if ($type instanceof Compound) {
            $others = array_values(array_filter(iterator_to_array($type), fn (Type $part): bool => ! $part instanceof Null_));
            $type = count($others) === 1 ? $others[0] : null;
        }

        if ($type instanceof AbstractList) {
            return $type->getKeyType() instanceof Integer ? $type->getValueType() : null;
        }

        if ($type instanceof Generic) {
            $types = $type->getTypes();

            return count($types) === 2 && $types[0] instanceof Integer ? $types[1] : null;
        }

        return null;
    }
}
