<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * A column by the name the database has for it, for one whose name Laravel would take apart: with a dot, an arrow or
 * " as " in it.
 */
final readonly class ExactColumn implements Expression
{
    public function __construct(private string $name) {}

    public function getValue(Grammar $grammar): string
    {
        // With the whole name for a prefix the grammar quotes it as it is.
        return $grammar->wrapTable('', $this->name);
    }
}
