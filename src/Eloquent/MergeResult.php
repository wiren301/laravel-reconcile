<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * What a merge did. Values are as stored. Every named relation is in $moved, $leftBehind and $deleted, also when it has
 * nothing there, and its rows go by their primary key, or by the key of the related record in a pivot table.
 */
final readonly class MergeResult
{
    /**
     * @param  class-string<Model>  $class
     * @param  array<string, array{from: mixed, to: mixed}>  $fieldsWritten  by column
     * @param  array<string, mixed>  $uniqueValuesMoved  column to the value the retired record gave up
     * @param  array<string, list<string>>  $moved
     * @param  array<string, list<array{key: string, reason: string}>>  $leftBehind  the reason is "paired" or "picked"
     * @param  array<string, list<string>>  $deleted  paired rows of the retired record
     *
     * @internal
     */
    public function __construct(
        public string $class,
        public int|string $keptKey,
        public int|string $retiredKey,
        public array $fieldsWritten,
        public array $uniqueValuesMoved,
        public array $moved,
        public array $leftBehind,
        public array $deleted,
        public Retire $retired,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'keptKey' => $this->keptKey,
            'retiredKey' => $this->retiredKey,
            'fieldsWritten' => $this->fieldsWritten,
            'uniqueValuesMoved' => $this->uniqueValuesMoved,
            'moved' => $this->moved,
            'leftBehind' => $this->leftBehind,
            'deleted' => $this->deleted,
            'retired' => $this->retired->value,
        ];
    }
}
