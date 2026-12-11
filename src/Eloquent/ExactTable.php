<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * A table by the name the database has for it, for one whose name Laravel would give a prefix or take apart.
 *
 * @internal
 */
final readonly class ExactTable implements Expression
{
    public function __construct(private ?string $schema, private string $name) {}

    public function getValue(Grammar $grammar): string
    {
        // With the whole name for a prefix the grammar quotes it as it is.
        return ($this->schema === null ? '' : $grammar->wrapTable('', $this->schema).'.').$grammar->wrapTable('', $this->name);
    }
}
