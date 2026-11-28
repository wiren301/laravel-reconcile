<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use IonDonos\Reconcile\Attributes\Key;

final class FloatKeyData
{
    public function __construct(#[Key] public float $id) {}
}
