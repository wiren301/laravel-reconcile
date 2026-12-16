<?php

namespace IonDonos\Reconcile\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\LogEntry;

final class ArrayChangeLog implements ChangeLog
{
    /** @var array<string, list<LogEntry>> */
    public static array $entries = [];

    public function write(Model $record, LogEntry $entry): void
    {
        self::$entries[$this->key($record)] = [$entry, ...self::$entries[$this->key($record)] ?? []];
    }

    public function of(Model $record, ?int $limit = null): Collection
    {
        return new Collection(array_slice(self::$entries[$this->key($record)] ?? [], 0, $limit));
    }

    private function key(Model $record): string
    {
        return $record->getMorphClass().'#'.$record->getKey();
    }
}
