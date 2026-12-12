<?php

namespace IonDonos\Reconcile\Exceptions;

final class CannotMerge extends ReconcileException
{
    /** @internal */
    public static function markColumnMissing(string $class): self
    {
        return new self(sprintf('%s: retire(Retire::Mark) needs a mark column.', $class));
    }

    /** @internal */
    public static function markColumnUnused(string $class, string $how): self
    {
        return new self(sprintf('%s: retire(Retire::%s) takes no column, only Retire::Mark writes one.', $class, $how));
    }

    /** @internal */
    public static function differentClasses(string $keepClass, int|string|null $keepKey, string $otherClass, int|string|null $otherKey): self
    {
        return self::because($keepClass, $keepKey, $otherClass, $otherKey, 'they are of different classes');
    }

    /** @internal */
    public static function differentConnections(string $class, int|string|null $keepKey, int|string|null $otherKey): self
    {
        return self::because($class, $keepKey, $class, $otherKey, 'they are on different database connections');
    }

    /** @internal */
    public static function unknownConnection(string $class, int|string $keepKey, int|string $otherKey, string $connection): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('the database connection %s is not configured', $connection));
    }

    /** @internal */
    public static function notStored(string $class, int|string|null $keepKey, int|string|null $otherKey, string $side): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('the %s record is not in the database', $side));
    }

    /** @internal */
    public static function sameRecord(string $class, int|string $keepKey, int|string $otherKey): self
    {
        return self::because($class, $keepKey, $class, $otherKey, 'they are the same record');
    }

    /** @internal */
    public static function retired(string $class, int|string $keepKey, int|string $otherKey, string $side): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('the %s record is already retired', $side));
    }

    /** @internal */
    public static function noRetirement(string $class, int|string $keepKey, int|string $otherKey): self
    {
        return self::because($class, $keepKey, $class, $otherKey, 'the model has no soft deletes, so it must say how to retire the other record, with retire(Retire::Mark) or retire(Retire::Delete)');
    }

    /** @internal */
    public static function unwritableColumn(string $class, int|string $keepKey, int|string $otherKey, string $column, string $wayOut): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('it would write to the column %s, and Laravel can write to another one when a name is a number or has a dot, an arrow or " as " in it; %s', $column, $wayOut));
    }

    /** @internal */
    public static function linkedOnAnotherColumn(string $class, int|string $keepKey, int|string $otherKey, string $relation, string $column): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('the relation %s links on %s, and only rows that link on the primary key can move', $relation, $column));
    }

    /** @internal */
    public static function onAnotherConnection(string $class, int|string $keepKey, int|string $otherKey, string $relation, string $connection): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('the rows of the relation %s are on another database connection (%s), and one transaction can\'t cover both', $relation, $connection));
    }

    /** @internal */
    public static function cancelled(string $class, int|string $keepKey, int|string $otherKey, string $cancelledClass, int|string $cancelledKey, string $action): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('a model event of %s %s cancelled its %s', $cancelledClass, $cancelledKey, $action));
    }

    /** @internal */
    public static function notMoved(string $class, int|string $keepKey, int|string $otherKey, string $relation): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('the rows of the relation %s were saved one by one, and not all of them point at the kept record now; a model event may have changed them', $relation));
    }

    /** @internal */
    public static function movedAway(string $class, int|string $keepKey, int|string $otherKey, string $relation): self
    {
        return self::because($class, $keepKey, $class, $otherKey, sprintf('not every row of the relation %s that moved is on the kept record now; a foreign key, a trigger or a model event took it away', $relation));
    }

    /** @internal */
    public static function notAModel(string $class): self
    {
        return new self(sprintf('Cannot merge %s: it is not a model class.', $class));
    }

    /**
     * @param  string|null  $class  null when the class itself is the entry that can't be read
     *
     * @internal
     */
    public static function unreadableEntry(?string $class, string $entry): self
    {
        return self::badEntry($class, $entry, 'missing or of the wrong type');
    }

    /** @internal */
    public static function impossibleKey(string $class, string $entry): self
    {
        return self::badEntry($class, $entry, 'not a key that the column can hold');
    }

    private static function badEntry(?string $class, string $entry, string $problem): self
    {
        return new self(sprintf('Cannot read a merge%s from this array: its %s is %s.', $class === null ? '' : ' of '.$class, $entry, $problem));
    }

    private static function because(string $keepClass, int|string|null $keepKey, string $otherClass, int|string|null $otherKey, string $reason): self
    {
        return new self(sprintf('Cannot merge %s %s into %s %s: %s.', $otherClass, $otherKey ?? '(no key)', $keepClass, $keepKey ?? '(no key)', $reason));
    }
}
