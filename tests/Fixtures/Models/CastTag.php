<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class CastTag extends Pivot
{
    public static ?string $roleCast = null;

    protected $table = 'customer_tag';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return self::$roleCast === null ? [] : ['role' => self::$roleCast];
    }
}
