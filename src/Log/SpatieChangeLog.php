<?php

namespace IonDonos\Reconcile\Log;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Exceptions\MissingPackage;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\ActivityLogger;

/**
 * Keeps the history in the log of spatie/laravel-activitylog, version 4 or 5, in the form it uses itself.
 */
final readonly class SpatieChangeLog implements ChangeLog
{
    public const LOG_NAME = 'reconcile';

    private const BUFFER = 'activitylog.buffer.enabled';

    /** The classes that write an entry, in version 5 and in version 4. An app can have an activity() function of its own. */
    private const LOGGER = 'Spatie\Activitylog\Support\ActivityLogger';

    private const LOGGER_4 = 'Spatie\Activitylog\ActivityLogger';

    /** Version 5 has a column for the changes, where version 4 puts them in the properties. */
    private bool $hasChanges;

    /** @internal */
    public function __construct(private Container $app, private Repository $config)
    {
        $this->hasChanges = class_exists(self::LOGGER);

        if (! $this->hasChanges && ! class_exists(self::LOGGER_4)) {
            throw MissingPackage::changeLog();
        }
    }

    public function write(Model $record, LogEntry $entry): void
    {
        $changes = array_filter(['attributes' => $entry->new, 'old' => $entry->old], fn (array $values): bool => $values !== []);
        $merge = $entry->merge === null ? [] : ['merge' => $entry->merge];

        /** @var ActivityLogger $logger */
        $logger = $this->app->make($this->hasChanges ? self::LOGGER : self::LOGGER_4);
        $logger->useLog(self::LOG_NAME)->performedOn($record)->event($entry->event->value);
        $this->hasChanges ? $logger->withChanges($changes)->withProperties($merge) : $logger->withProperties([...$changes, ...$merge]);

        $this->withoutBuffer(fn () => $logger->log($entry->event->value));
    }

    public function of(Model $record, ?int $limit = null): Collection
    {
        /** @var class-string<Model> $class */
        $class = $this->config->get('activitylog.activity_model') ?? Activity::class;
        $activity = new $class;

        $query = $activity->newQuery()
            ->where('log_name', '=', self::LOG_NAME)
            ->whereIn('event', array_column(LogEvent::cases(), 'value'))
            ->where('subject_type', '=', $record->getMorphClass())
            ->where('subject_id', '=', $record->getKey())
            ->orderByDesc($activity->getCreatedAtColumn() ?? 'created_at')
            ->orderByDesc($activity->getKeyName());

        return ($limit === null ? $query : $query->limit($limit))->get()->toBase()->map($this->entry(...));
    }

    /**
     * Version 5 can hold entries back until the response is sent. They would then survive a rollback, and not be in the
     * history until that time.
     *
     * @param  Closure(): mixed  $write
     */
    private function withoutBuffer(Closure $write): void
    {
        $buffer = $this->config->get(self::BUFFER);
        $buffer === null ? null : $this->config->set(self::BUFFER, false);

        try {
            $write();
        } finally {
            $buffer === null ? null : $this->config->set(self::BUFFER, $buffer);
        }
    }

    private function entry(Model $activity): LogEntry
    {
        // As stored. An app can have other casts, and in strict mode a column that isn't there can't be asked for.
        $row = $activity->getAttributes();
        $properties = $this->decode($row['properties'] ?? null);
        // Also from the properties: an entry of version 4 can still have its changes there after an upgrade.
        $changes = $this->decode($row['attribute_changes'] ?? null) ?: $properties;
        $atColumn = $activity->getCreatedAtColumn() ?? 'created_at';
        $at = $activity->getAttribute($atColumn);
        $type = $row['causer_type'] ?? null;
        $id = LogValue::storedKey($row['causer_id'] ?? null);

        return new LogEntry(
            LogEvent::from(is_string($row['event']) ? $row['event'] : ''),
            is_array($changes['old'] ?? null) ? $changes['old'] : [],
            is_array($changes['attributes'] ?? null) ? $changes['attributes'] : [],
            $at instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($at) : throw UnreadableValue::for($activity::class, $atColumn, FieldType::DateTime, $at),
            is_string($type) && $id !== null ? ['type' => $type, 'id' => $id] : null,
            is_array($properties['merge'] ?? null) ? $properties['merge'] : null,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(mixed $json): array
    {
        $values = is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;

        return is_array($values) ? $values : [];
    }
}
