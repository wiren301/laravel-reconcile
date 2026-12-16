<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\ChangeRecorder;
use IonDonos\Reconcile\Log\LogEntry;
use ReflectionMethod;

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
        // A method of the class itself replaces the one of this trait, and then nothing would be logged.
        if ((new ReflectionMethod(self::class, 'fireModelEvent'))->getFileName() !== __FILE__) {
            throw InvalidConfiguration::ownEvents(self::class);
        }
    }

    /**
     * Not with listeners: one that runs earlier can save the record again, and one that returns a value can stop the rest.
     *
     * @internal
     *
     * @param  string  $event
     * @param  bool  $halt
     * @return mixed
     */
    protected function fireModelEvent($event, $halt = true)
    {
        if (static::getEventDispatcher() === null || static::getEventDispatcher() instanceof NullDispatcher) {
            return parent::fireModelEvent($event, $halt);
        }

        $recorder = Container::getInstance()->make(ChangeRecorder::class);
        $recorder->firing($event, $this);
        $result = parent::fireModelEvent($event, $halt);

        $recorder->fired($event, $this);

        return $result;
    }

    /**
     * @internal
     *
     * @param  Builder<static>  $query
     * @return bool
     */
    protected function performUpdate(Builder $query)
    {
        return Container::getInstance()->make(ChangeRecorder::class)->duringSave($this, fn (): bool => parent::performUpdate($query));
    }
}
