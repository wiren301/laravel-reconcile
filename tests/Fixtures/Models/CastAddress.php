<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Models;

class CastAddress extends Address
{
    public static ?string $cityCast = null;

    protected $table = 'addresses';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return self::$cityCast === null ? [] : ['city' => self::$cityCast];
    }
}
