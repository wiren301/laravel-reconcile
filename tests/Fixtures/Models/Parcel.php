<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Its key is whatever the column holds: twoLinks() makes the table, with integers or with strings.
 */
class Parcel extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected $guarded = [];
}
