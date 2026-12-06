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

    /**
     * Whether Laravel reads more than one column's name in it. A query can be given the column itself, but the columns
     * of an update are always names: `old.phone` would be written to `phone`.
     */
    public static function isTakenApart(string $name): bool
    {
        return preg_match('/\.|->| as /i', $name) === 1;
    }

    public function getValue(Grammar $grammar): string
    {
        // With the whole name for a prefix the grammar quotes it as it is.
        return $grammar->wrapTable('', $this->name);
    }
}
