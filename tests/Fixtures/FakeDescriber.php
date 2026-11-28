<?php

namespace IonDonos\Reconcile\Tests\Fixtures;

use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\Describer;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;

final class FakeDescriber implements Describer
{
    public function supports(object|string $subject): bool
    {
        return $subject === CustomerData::class || $subject instanceof CustomerData;
    }

    public function shape(string $class): Shape
    {
        return new Shape('fake', []);
    }

    public function snapshot(object $subject): Snapshot
    {
        return new Snapshot($this->shape($subject::class), [], $subject);
    }
}
