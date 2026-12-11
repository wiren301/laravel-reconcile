<?php

namespace IonDonos\Reconcile\Eloquent;

/** @internal */
final class ConnectionName
{
    /**
     * The name in the config: Laravel reaches the same database under name::read, name::write and name::direct.
     */
    public static function withoutSuffix(string $name): string
    {
        return preg_replace('/::(read|write|direct)$/', '', $name) ?? $name;
    }
}
