<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired once the merge is committed, after the outermost transaction.
 */
final class RecordsMerged
{
    use Dispatchable;

    /**
     * @param  Model  $kept  as it is after the merge
     * @param  Model  $retired  the same, or as it was last when the merge deleted it
     *
     * @internal
     */
    public function __construct(public Model $kept, public Model $retired, public MergeResult $result) {}
}
