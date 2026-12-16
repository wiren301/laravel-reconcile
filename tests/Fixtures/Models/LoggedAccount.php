<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use IonDonos\Reconcile\Eloquent\LogsChanges;

class LoggedAccount extends Account
{
    use LogsChanges;

    protected $table = 'accounts';
}
