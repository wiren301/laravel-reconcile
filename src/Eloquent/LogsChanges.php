<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\ChangeRecorder;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Log\LogEvent;

/**
 * Logs every change that is saved through the model.
 */
trait LogsChanges
{
    /**
     * What happened to this record, newest first.
     *
     * @return Collection<int, LogEntry>
     */
    public function history(?int $limit = null): Collection
    {
        return $this->getKey() === null ? new Collection : Container::getInstance()->make(ChangeLog::class)->of($this, $limit);
    }

    /** @internal */
    public static function bootLogsChanges(): void
    {
        // The recorder is looked up at each event: a model boots once, and a new request or job gets another one.
        foreach (['creating', 'updating', 'deleting'] as $event) {
            static::registerModelEvent($event, function (Model $model): void {
                Container::getInstance()->make(ChangeRecorder::class)->prepare($model);
            });
        }

        static::registerModelEvent('saving', function (Model $model): void {
            Container::getInstance()->make(ChangeRecorder::class)->saving($model);
        });

        foreach ([LogEvent::Created, LogEvent::Updated, LogEvent::Deleted, LogEvent::Restored] as $event) {
            static::registerModelEvent($event->value, function (Model $model) use ($event): void {
                Container::getInstance()->make(ChangeRecorder::class)->record($event, $model);
            });
        }

        static::registerModelEvent('saved', function (Model $model): void {
            Container::getInstance()->make(ChangeRecorder::class)->saved($model);
        });
    }
}
