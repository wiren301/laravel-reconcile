<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class SealedTag extends Pivot
{
    protected $table = 'customer_tag';

    protected $casts = ['role' => 'encrypted'];
}
