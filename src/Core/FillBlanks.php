<?php

namespace IonDonos\Reconcile\Core;

final class FillBlanks implements PickPolicy
{
    public function choose(Change $change, Sameness $sameness): Choice
    {
        return match ($change->kind) {
            ChangeKind::Added => Choice::Take,
            ChangeKind::Removed => Choice::Keep,
            ChangeKind::Changed => $this->insidePairedItem($change) || ! $sameness->isEmpty($change->field, $change->old) || $sameness->isEmpty($change->field, $change->new)
                ? Choice::Keep
                : Choice::Take,
        };
    }

    private function insidePairedItem(Change $change): bool
    {
        $last = count($change->segments) - 1;

        foreach ($change->segments as $index => $segment) {
            if ($segment instanceof ItemKey && $index < $last) {
                return true;
            }
        }

        return false;
    }
}
