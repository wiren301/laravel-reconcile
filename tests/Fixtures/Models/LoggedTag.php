<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use IonDonos\Reconcile\Eloquent\LogsChanges;

class LoggedTag extends SealedTag
{
    use LogsChanges;
}
