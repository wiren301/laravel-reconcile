<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class Seat extends Model
{
    public $timestamps = false;

    protected $table = 'member_seats';

    protected $guarded = [];
}
