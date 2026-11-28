<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class SelfReferencingData
{
    public function __construct(public ?SelfReferencingData $parent) {}
}
