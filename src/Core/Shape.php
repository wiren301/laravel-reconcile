<?php

namespace IonDonos\Reconcile\Core;

use IonDonos\Reconcile\Exceptions\CannotDescribe;

final readonly class Shape
{
    /**
     * @param  list<Field>  $fields
     * @param  list<string>  $key
     */
    public function __construct(
        public string $name,
        public array $fields,
        public array $key = [],
    ) {}

    public function field(string $name): Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        throw CannotDescribe::field($this->name, $name, 'it has no such field');
    }
}
