<?php

namespace IonDonos\Reconcile\Eloquent;

/**
 * A link to the model that no relation covers. No row uses it for the other record, so it doesn't stop the merge.
 */
final readonly class Note
{
    /** @internal */
    public function __construct(public string $table, public string $column) {}

    /**
     * @return array{table: string, column: string}
     */
    public function toArray(): array
    {
        return ['table' => $this->table, 'column' => $this->column];
    }
}
