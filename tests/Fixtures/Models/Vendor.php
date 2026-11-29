<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;

class Vendor extends Model
{
    use Reconcilable;

    public static ?Closure $configure = null;

    public $timestamps = false;

    protected $guarded = [];

    public function reconcile(Reconciliation $r): Reconciliation
    {
        if (self::$configure !== null) {
            (self::$configure)($r);
        }

        return $r;
    }

    /** @return HasMany<VendorContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(VendorContact::class);
    }

    /** @return HasMany<VendorNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(VendorNote::class);
    }

    /** @return HasMany<VendorFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(VendorFile::class);
    }
}
