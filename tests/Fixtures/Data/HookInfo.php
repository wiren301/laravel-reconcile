<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Spatie\LaravelData\Data;

/**
 * Needs PHP 8.4.
 */
final class HookInfo extends Data
{
    public string $shout {
        get => strtoupper($this->name);
    }

    public function __construct(public string $name) {}
}
