<?php

namespace IonDonos\Reconcile\Exceptions;

final class MissingPackage extends ReconcileException
{
    /** @internal */
    public static function for(string $package, string $feature): self
    {
        return new self(sprintf('%s needs the %s package. Install it with: composer require %s', $feature, $package, $package));
    }

    /** @internal */
    public static function changeLog(): self
    {
        return new self('LogsChanges needs a log to write to. Install the one of spatie with: composer require spatie/laravel-activitylog. Or set change_log in config/reconcile.php to IonDonos\Reconcile\Log\TableChangeLog::class.');
    }
}
