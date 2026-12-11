<?php

namespace IonDonos\Reconcile\Eloquent;

/**
 * Something that stops a merge until the model's settings, a pick or the data change.
 */
final readonly class Conflict
{
    /**
     * @param  list<string>  $columns
     * @param  int  $count  how many rows it is about
     * @param  string  $detail  never holds the value of a field, because it ends up in the message of MergeBlocked
     *
     * @internal
     */
    public function __construct(
        public ConflictKind $kind,
        public string $table,
        public array $columns,
        public int $count,
        public string $detail,
    ) {}

    /**
     * @return array{kind: string, table: string, columns: list<string>, count: int, detail: string}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'table' => $this->table,
            'columns' => $this->columns,
            'count' => $this->count,
            'detail' => $this->detail,
        ];
    }
}
