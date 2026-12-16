<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use IonDonos\Reconcile\Eloquent\LogsChanges;

class LoggedOrder extends Order
{
    use LogsChanges;

    protected $table = 'orders';
}
