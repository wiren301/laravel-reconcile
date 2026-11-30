<?php

namespace IonDonos\Reconcile\Facades;

use Illuminate\Support\Facades\Facade;
use IonDonos\Reconcile\Reconciler;

/**
 * @method static \IonDonos\Reconcile\Core\Shape shape(string $class)
 * @method static \IonDonos\Reconcile\Core\ChangeSet diff(object $before, object $after)
 * @method static ($keep is \Illuminate\Database\Eloquent\Model ? \IonDonos\Reconcile\Eloquent\ModelMerge : \IonDonos\Reconcile\ObjectMerge) merge(object $keep, object $other)
 *
 * @see Reconciler
 */
final class Reconcile extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Reconciler::class;
    }
}
