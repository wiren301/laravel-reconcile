<?php

namespace IonDonos\Reconcile\Log;

use DateTimeImmutable;
use IonDonos\Reconcile\Core\ChangeKind;

/**
 * One thing that happened to a record.
 */
final readonly class LogEntry
{
    /**
     * @param  array<array-key, mixed>  $old  by column. A changed column that isn't in here was saved without knowing its old value.
     * @param  array<array-key, mixed>  $new  by column
     * @param  array{type: string, id: int|string}|null  $by  the user, or null when nobody was logged in
     * @param  array<array-key, mixed>|null  $merge  only for a merge
     */
    public function __construct(
        public LogEvent $event,
        public array $old,
        public array $new,
        public DateTimeImmutable $at,
        public ?array $by = null,
        public ?array $merge = null,
    ) {}

    /**
     * In the form of a difference. One whose old value isn't known has no key "old".
     *
     * @return list<array{path: string, kind: string, old?: mixed, new: mixed}>
     */
    public function changes(): array
    {
        $changes = [];

        foreach ($this->new as $column => $new) {
            $path = (string) $column;

            $changes[] = match (true) {
                array_key_exists($column, $this->old) => ['path' => $path, 'kind' => ChangeKind::Changed->value, 'old' => $this->old[$column], 'new' => $new],
                $this->event === LogEvent::Created => ['path' => $path, 'kind' => ChangeKind::Added->value, 'old' => null, 'new' => $new],
                default => ['path' => $path, 'kind' => ChangeKind::Changed->value, 'new' => $new],
            };
        }

        foreach (array_diff_key($this->old, $this->new) as $column => $old) {
            $changes[] = ['path' => (string) $column, 'kind' => ChangeKind::Removed->value, 'old' => $old, 'new' => null];
        }

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event' => $this->event->value,
            'at' => $this->at->format('Y-m-d\TH:i:sP'),
            'by' => $this->by,
            'changes' => $this->changes(),
            'merge' => $this->merge,
        ];
    }
}
