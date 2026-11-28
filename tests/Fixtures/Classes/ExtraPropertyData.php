<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class ExtraPropertyData
{
    public string $extra = '';

    public function __construct(public string $name) {}
}
