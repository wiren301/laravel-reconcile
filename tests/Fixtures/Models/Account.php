<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;

class Account extends Model
{
    use HasUlids, Reconcilable;

    public static ?Closure $configure = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected $guarded = [];

    public function reconcile(Reconciliation $r): Reconciliation
    {
        if (self::$configure !== null) {
            (self::$configure)($r);
        }

        return $r;
    }

    /** @return HasMany<AccountEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(AccountEntry::class, 'account_code');
    }
}
