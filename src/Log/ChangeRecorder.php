<?php

namespace IonDonos\Reconcile\Log;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Eloquent\CastTypes;
use IonDonos\Reconcile\Eloquent\ConnectionName;
use IonDonos\Reconcile\Eloquent\LogsChanges;
use IonDonos\Reconcile\Eloquent\MergeResult;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\SchemaCache;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use Throwable;
use WeakMap;

/**
 * Makes the entries of models that use LogsChanges.
 *
 * @internal
 */
final class ChangeRecorder
{
    private const TRAITS_OF_SPATIE = ['Spatie\Activitylog\Models\Concerns\LogsActivity', 'Spatie\Activitylog\Traits\LogsActivity'];

    /** @var WeakMap<Model, true> */
    private WeakMap $saving;

    /** @var list<array{class-string<Model>, string, int|string|null}> */
    private array $merging = [];

    public function __construct(
        private readonly Container $app,
        private readonly ModelDescriber $describer,
        private readonly SchemaCache $schema,
        private readonly Sameness $sameness,
    ) {
        $this->saving = new WeakMap;
    }

    public static function isLogged(Model $model): bool
    {
        return in_array(LogsChanges::class, class_uses_recursive($model), true);
    }

    /**
     * Stops on a wrong setup while nothing is saved yet. Later, the record would be saved without an entry.
     */
    public function prepare(Model $model): void
    {
        $this->app->make(ChangeLog::class);

        if (array_intersect(self::TRAITS_OF_SPATIE, class_uses_recursive($model)) !== []) {
            throw InvalidConfiguration::loggedTwice($model::class);
        }

        if (! in_array($model->getKeyName(), array_column($this->schema->columns($this->schema->connectionName($model), $model->getTable()), 'name'), true)) {
            throw InvalidConfiguration::noKey($model::class, $model->getKeyName());
        }

        // Throws when the app requires a morph map and the model isn't in it.
        $model->getMorphClass();
    }

    /**
     * Marks a save(), because increment() and decrement() fire the same "updated" while they leave other changes unsaved.
     */
    public function saving(Model $model): void
    {
        $this->saving[$model] = true;
    }

    public function saved(Model $model): void
    {
        unset($this->saving[$model]);
    }

    /**
     * Leaves out the entries of both records while they merge: recordMerge() gives each of them one, with all that changed.
     *
     * @template T
     *
     * @param  Closure(): T  $merge
     * @return T
     */
    public function during(Model $keep, Model $other, Closure $merge): mixed
    {
        // A listener can start another merge in the middle of this one.
        $outer = $this->merging;
        $this->merging = [...$outer, $this->identify($keep), $this->identify($other)];

        try {
            return $merge();
        } finally {
            $this->merging = $outer;
        }
    }

    /**
     * @param  Model  $kept  as it is now
     * @param  array<array-key, mixed>  $keptBefore  as stored
     * @param  Model|null  $other  as it is now, or null when the merge deleted it for good
     * @param  array<array-key, mixed>  $otherBefore  as stored
     */
    public function recordMerge(Model $kept, array $keptBefore, ?Model $other, array $otherBefore, MergeResult $result): void
    {
        $this->write($kept, LogEvent::Merged, $this->differences($kept, $keptBefore, $kept->getAttributes()), [
            'from' => LogValue::key($result->retiredKey),
            'moved' => $this->readable($result->moved),
            'leftBehind' => $this->readable($result->leftBehind),
            'deleted' => $this->readable($result->deleted),
            'retired' => $result->retired->value,
        ]);

        $retired = $other ?? (clone $kept)->setRawAttributes($otherBefore, true);
        $changes = $other === null ? [$this->values($retired, $otherBefore), []] : $this->differences($other, $otherBefore, $other->getAttributes());
        $this->write($retired, LogEvent::Merged, $changes, ['into' => LogValue::key($result->keptKey), 'retired' => $result->retired->value]);
    }

    public function record(LogEvent $event, Model $model): void
    {
        if (in_array($this->identify($model), $this->merging, true)) {
            return;
        }

        [$old, $new] = match ($event) {
            LogEvent::Created => [[], $this->values($model, $this->written($model, array_keys($model->getAttributes())))],
            LogEvent::Updated => $this->differences($model, $model->getRawOriginal(), $this->written($model, array_keys($model->getChanges()))),
            // Not the attributes: they can hold a change that was never saved.
            LogEvent::Deleted => [$this->values($model, $model->getRawOriginal()), []],
            default => [[], []],
        };

        if ($event === LogEvent::Updated && $new === []) {
            return;
        }

        if ($model->getKey() === null) {
            throw InvalidConfiguration::unknownKey($model::class, $model->getKeyName());
        }

        $this->write($model, $event, [$old, $new]);
    }

    /**
     * @param  array{array<string, mixed>, array<string, mixed>}  $changes  the old and the new values
     * @param  array<string, mixed>|null  $merge
     */
    private function write(Model $model, LogEvent $event, array $changes, ?array $merge = null): void
    {
        $this->app->make(ChangeLog::class)->write($model, new LogEntry($event, $changes[0], $changes[1], Carbon::now()->toDateTimeImmutable(), $this->by(), $merge));
    }

    /**
     * @return array{class-string<Model>, string, int|string|null}
     */
    private function identify(Model $model): array
    {
        return [$model::class, ConnectionName::withoutSuffix($this->schema->connectionName($model)), LogValue::key($model->getKey())];
    }

    /**
     * Row keys as JSON can hold them.
     *
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private function readable(array $rows): array
    {
        return array_map(fn (mixed $row): mixed => is_array($row) ? $this->readable($row) : LogValue::key($row), $rows);
    }

    /**
     * What was stored in these columns, where the model itself doesn't know that for sure.
     *
     * @param  list<array-key>  $columns
     * @return array<array-key, mixed>
     */
    private function written(Model $model, array $columns): array
    {
        $values = array_intersect_key($model->getAttributes(), array_flip($columns));
        $isSave = isset($this->saving[$model]);
        $unknown = [];

        foreach ($this->fields($model) as $field) {
            if (array_key_exists($field->name, $values) && (! $isSave || $values[$field->name] instanceof Expression)) {
                $unknown[] = $field->name;
            }
        }

        if ($unknown === []) {
            return $values;
        }

        try {
            return array_replace($values, $this->describer->storedValues($model, $unknown));
        } catch (CannotDescribe) {
            // The record is gone, so nothing was saved.
            return [];
        }
    }

    /**
     * The fields that have a value.
     *
     * @param  array<array-key, mixed>  $stored
     * @return array<string, mixed> by column
     */
    private function values(Model $model, array $stored): array
    {
        $values = [];

        foreach ($this->fields($model) as $field) {
            $value = $stored[$field->name] ?? null;

            try {
                $cast = $value === null ? null : $this->cast($model, $field, $stored);
                $isEmpty = $this->sameness->isEmpty($field, $cast);
                $value = $this->shown($model, $field, $value, $cast);
            } catch (Throwable) {
                $isEmpty = false;
            }

            if (! $isEmpty) {
                $values[$field->name] = LogValue::of($value);
            }
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $before  as stored. Without a column that the record was loaded without.
     * @param  array<array-key, mixed>  $after  as stored, only the columns to look at
     * @return array{array<string, mixed>, array<string, mixed>} the old and the new values, by column
     */
    private function differences(Model $model, array $before, array $after): array
    {
        $old = $new = [];

        foreach ($this->fields($model) as $field) {
            if (! array_key_exists($field->name, $after)) {
                continue;
            }

            $isKnown = array_key_exists($field->name, $before);
            [$from, $to] = [$before[$field->name] ?? null, $after[$field->name]];

            try {
                $castFrom = $isKnown ? $this->cast($model, $field, $before) : null;
                $castTo = $this->cast($model, $field, $after);
                $isSame = $isKnown && $this->sameness->same($field, $castFrom, $castTo, $model::class, $field->name);

                [$from, $to] = [$this->shown($model, $field, $from, $castFrom), $this->shown($model, $field, $to, $castTo)];
            } catch (Throwable) {
                // The record is saved already, and a value that a rule or cast can't read is no reason to stop.
                $isSame = $isKnown && $from === $to;
            }

            if (! $isSame) {
                $old += $isKnown ? [$field->name => LogValue::of($from)] : [];
                $new[$field->name] = LogValue::of($to);
            }
        }

        return [$old, $new];
    }

    /**
     * @param  array<array-key, mixed>  $stored
     */
    private function cast(Model $model, Field $field, array $stored): mixed
    {
        // On a copy, because a cast can keep its result on the model.
        return CastTypes::read((clone $model)->setRawAttributes($stored), [$field->name])[$field->name];
    }

    /**
     * What goes in the log for a value. An encrypted one stays encrypted, and the hash of a password is no use to anyone
     * who should read a log.
     */
    private function shown(Model $model, Field $field, mixed $stored, mixed $cast): mixed
    {
        $type = $model->getCasts()[$field->name] ?? null;

        return match (true) {
            ! is_string($type), $cast === null => $cast,
            strtolower($type) === 'hashed' => 'a hashed value',
            CastTypes::isEncrypted($type) => $stored,
            default => $cast,
        };
    }

    /**
     * @return list<Field>
     */
    private function fields(Model $model): array
    {
        $token = $model instanceof Authenticatable ? $model->getRememberTokenName() : null;

        return array_values(array_filter($this->describer->columnFields($model), fn (Field $field): bool => $field->name !== $token));
    }

    /**
     * @return array{type: string, id: int|string}|null
     */
    private function by(): ?array
    {
        $user = $this->app->bound(Auth::class) ? $this->app->make(Auth::class)->guard()->user() : null;
        $id = LogValue::key($user?->getAuthIdentifier());

        return $user !== null && $id !== null ? ['type' => $this->typeOf($user), 'id' => $id] : null;
    }

    private function typeOf(Authenticatable $user): string
    {
        return $user instanceof Model ? $user->getMorphClass() : $user::class;
    }
}
