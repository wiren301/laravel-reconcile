<?php

namespace IonDonos\Reconcile\Log;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Where the history of records is kept. Set your own in config/reconcile.php as change_log.
 */
interface ChangeLog
{
    public function write(Model $record, LogEntry $entry): void;

    /**
     * @return Collection<int, LogEntry> newest first
     */
    public function of(Model $record, ?int $limit = null): Collection;
}
