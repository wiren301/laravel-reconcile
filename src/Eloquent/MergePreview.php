<?php

namespace IonDonos\Reconcile\Eloquent;

use IonDonos\Reconcile\Core\ChangeSet;

/**
 * What a merge would do. Every named relation is in $moving, $staying and $paired, also when it has nothing there.
 */
final readonly class MergePreview
{
    /**
     * @param  ChangeSet  $fields  the record's own fields, without its relations
     * @param  array<string, string>  $fieldChoices  path to choice
     * @param  array<string, list<string>>  $moving  relation to the keys of the rows that move
     * @param  array<string, list<array{key: string, reason: string}>>  $staying  rows left on the other record; the reason is "picked" or "paired"
     * @param  array<string, list<array{key: string, choice: string, changes: ChangeSet}>>  $paired  rows both records have; the choice is "leave" or "delete"
     * @param  list<Conflict>  $conflicts  what stops the merge
     * @param  list<Note>  $notes
     * @param  array<string, mixed>  $uniqueMoves  column to the value, as stored, that the other record gives up so the kept one can have it
     *
     * @internal
     */
    public function __construct(
        public ChangeSet $fields,
        public array $fieldChoices,
        public array $moving,
        public array $staying,
        public array $paired,
        public array $conflicts = [],
        public array $notes = [],
        public array $uniqueMoves = [],
    ) {}

    public function isBlocked(): bool
    {
        return $this->conflicts !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'fields' => $this->fields->toArray(),
            'fieldChoices' => $this->fieldChoices,
            'moving' => $this->moving,
            'staying' => $this->staying,
            'paired' => array_map(fn (array $rows): array => array_map(
                fn (array $row): array => ['key' => $row['key'], 'choice' => $row['choice'], 'changes' => $row['changes']->toArray()],
                $rows,
            ), $this->paired),
            'conflicts' => array_map(fn (Conflict $conflict): array => $conflict->toArray(), $this->conflicts),
            'notes' => array_map(fn (Note $note): array => $note->toArray(), $this->notes),
            'uniqueMoves' => $this->uniqueMoves,
        ];
    }
}
