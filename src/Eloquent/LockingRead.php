<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Query\Builder;

/**
 * MySQL answers a plain read in a transaction from a snapshot, which can be older than the lock on the records. Only a
 * locking read gives what is stored now.
 *
 * @internal
 */
final class LockingRead
{
    /**
     * The rows of a query to count, or to see whether there are any. PostgreSQL refuses a lock on a count or on distinct
     * values, so they are locked in a query of their own.
     *
     * @param  list<string>  $columns
     */
    public static function of(Builder $rows, array $columns, bool $isLocking): Builder
    {
        return $isLocking
            ? $rows->newQuery()->fromSub((clone $rows)->select($columns)->lockForUpdate(), 'locked')->useWritePdo()
            : $rows;
    }
}
