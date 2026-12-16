<?php

namespace IonDonos\Reconcile\Describers;

use phpDocumentor\Reflection\Type;
use ReflectionProperty;

/** @internal */
final readonly class ClassProperty
{
    /**
     * @param  string  $type  the one type it has next to null
     * @param  Type|null  $documented  what its doc comment says, for a list
     */
    public function __construct(
        public ReflectionProperty $property,
        public string $type,
        public bool $nullable,
        public ?Type $documented = null,
    ) {}
}
