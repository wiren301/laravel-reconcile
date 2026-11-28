<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Core\Snapshot;

interface SnapshotsPairs
{
    /**
     * @return array{0: Snapshot, 1: Snapshot}
     */
    public function snapshotPair(object $a, object $b): array;
}
