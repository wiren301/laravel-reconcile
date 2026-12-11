<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds the has-one rows where the kept record has a soft-deleted row and the other one a live row. They are paired,
 * because there is only room for one, so the live one would be left behind or deleted.
 *
 * @internal
 */
final readonly class TrashedRowInspector
{
    /**
     * @param  list<RelatedRow>  $rows
     * @return list<Conflict>
     */
    public function inspect(Model $keep, Model $other, array $rows): array
    {
        $conflicts = [];

        foreach ($rows as $row) {
            if (! $this->isTrashed($row->kept?->source) || $this->isTrashed($row->other->source)) {
                continue;
            }

            $place = RelationLists::place($other, $row->relation);
            $conflicts[] = new Conflict(ConflictKind::KeptRowTrashed, $place['table'], [$place['column']], 1, sprintf(
                'The row of %s %s in the relation %s is soft-deleted and the one of %s %s is not, so %s %s would end up without a live one. Restore or remove the soft-deleted row of %s %s in %s first.',
                $keep::class, ModelDescriber::keyOf($keep), $row->relation, $other::class, ModelDescriber::keyOf($other),
                $keep::class, ModelDescriber::keyOf($keep), $keep::class, ModelDescriber::keyOf($keep), $place['table'],
            ));
        }

        return $conflicts;
    }

    private function isTrashed(?object $row): bool
    {
        return $row instanceof Model && StoredValue::isTrashed($row);
    }
}
