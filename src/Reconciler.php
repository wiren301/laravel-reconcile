<?php

namespace IonDonos\Reconcile;

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Diff;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Core\PickPolicy;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\DescriberRegistry;
use IonDonos\Reconcile\Describers\Rebuilds;
use IonDonos\Reconcile\Describers\SnapshotsPairs;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\ModelMerge;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\ClassMismatch;

final readonly class Reconciler
{
    /** @internal */
    public function __construct(
        private DescriberRegistry $describers,
        private Sameness $sameness,
        private PickPolicy $policy,
    ) {}

    public function shape(string $class): Shape
    {
        return $this->describers->for($class)->shape($class);
    }

    public function diff(object $before, object $after): ChangeSet
    {
        [$a, $b] = $this->snapshots($before, $after);

        return (new Diff($this->sameness))->between($a, $b);
    }

    /**
     * @return ($keep is Model ? ModelMerge : ObjectMerge)
     */
    public function merge(object $keep, object $other): ObjectMerge|ModelMerge
    {
        if ($keep instanceof Model && $other instanceof Model) {
            $describer = $this->describers->for($keep);

            if ($describer instanceof ModelDescriber) {
                return ModelMerge::plan($keep, $other, $describer, $this->sameness, $this->policy);
            }
        }

        [$a, $b] = $this->snapshots($keep, $other);
        $rebuilds = $this->describers->for($keep);

        if (! $rebuilds instanceof Rebuilds) {
            throw CannotDescribe::noDescriber($keep::class);
        }

        $changes = (new Diff($this->sameness))->between($a, $b);

        return new ObjectMerge(MergePlan::make($a, $b, $changes, $this->policy, $this->sameness), $rebuilds);
    }

    /**
     * @return array{0: Snapshot, 1: Snapshot}
     */
    private function snapshots(object $a, object $b): array
    {
        if ($a::class !== $b::class) {
            throw ClassMismatch::between($a::class, $b::class);
        }

        $describer = $this->describers->for($a);

        return $describer instanceof SnapshotsPairs
            ? $describer->snapshotPair($a, $b)
            : [$describer->snapshot($a), $describer->snapshot($b)];
    }
}
