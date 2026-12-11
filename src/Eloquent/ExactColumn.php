<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * A column by the name the database has for it, for one whose name Laravel would take apart: with a dot, an arrow or
 * " as " in it.
 *
 * @internal
 */
final readonly class ExactColumn implements Expression
{
    /**
     * @param  string|null  $alias  for a select
     */
    public function __construct(private string $name, private ?string $alias = null) {}

    /**
     * Whether an update by Laravel writes to the column itself. A query can be given the column as it is, but an update
     * only takes names, and `old.phone` would be written to `phone`.
     */
    public static function isWritable(string $name): bool
    {
        return preg_match('/\.|->| as /i', $name) !== 1 && ! self::isNumber($name);
    }

    /**
     * Whether PHP makes a number of the name as an array key. Laravel merges the columns of an update with array_merge(),
     * which counts such keys from 0 again: `2024` would be written to a column `0`.
     */
    public static function isNumber(string $name): bool
    {
        return (string) (int) $name === $name;
    }

    public function getValue(Grammar $grammar): string
    {
        // With the whole name for a prefix the grammar quotes it as it is.
        return $grammar->wrapTable('', $this->name).($this->alias === null ? '' : ' as '.$grammar->wrapTable('', $this->alias));
    }
}
