<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use IonDonos\Reconcile\Eloquent\LogsChanges;
use IonDonos\Reconcile\Tests\Fixtures\SpatieLogsActivity;

class TwiceLogged extends Order
{
    use LogsChanges, SpatieLogsActivity;

    protected $table = 'orders';

    public function getActivitylogOptions(): never
    {
        throw new \LogicException('Nothing is saved, so nothing asks for this.');
    }
}
