<?php

namespace IonDonos\Reconcile\Core;

final readonly class Field
{
    /**
     * @param  list<Rule>  $rules
     * @param  class-string<\BackedEnum>|null  $enum
     */
    public function __construct(
        public string $name,
        public FieldType $type,
        public bool $nullable,
        public array $rules = [],
        public ?Shape $shape = null,
        public ?FieldType $itemType = null,
        public ?string $enum = null,
    ) {}
}
