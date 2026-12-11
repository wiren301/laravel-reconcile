<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * What ModelMergeWriter has to write: a plan that was checked against the locked records. Rows go by their stored key.
 *
 * @internal
 */
final readonly class MergeWork
{
    /**
     * @param  array<string, list<string>>  $moving
     * @param  array<string, list<array{key: string, reason: string}>>  $staying
     * @param  array<string, list<string>>  $deleting
     * @param  list<array<string, list<string>>>  $deleteSteps  the same rows, in the order in which the foreign keys accept it
     */
    public function __construct(
        public Model $keep,
        public int|string $keepKey,
        public Model $other,
        public int|string $otherKey,
        public Reconciliation $settings,
        public MergePreview $preview,
        public array $moving,
        public array $staying,
        public array $deleting,
        public array $deleteSteps,
    ) {}
}
