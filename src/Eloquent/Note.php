<?php

namespace IonDonos\Reconcile\Eloquent;

/**
 * Something worth knowing about a merge that doesn't stop it.
 */
final readonly class Note
{
    /**
     * @param  list<string>  $columns
     * @param  int  $count  how many rows it is about
     * @param  string  $detail  never holds the value of a field
     *
     * @internal
     */
    public function __construct(
        public NoteKind $kind,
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
