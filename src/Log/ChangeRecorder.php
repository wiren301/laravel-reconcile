<?php

namespace IonDonos\Reconcile\Log;

use Closure;
use DateTimeInterface;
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

    /** @var WeakMap<Model, bool> models in a save(): false until that fires "updating", then true */
    private WeakMap $saving;

    /** @var WeakMap<Model, array<string, mixed>> the original of a column at the time its change was logged */
    private WeakMap $logged;

    /** @var WeakMap<Model, array<array-key, mixed>> what was stored before the change */
    private WeakMap $before;

    /** @var list<array{class-string<Model>, string, int|string|null}> */
    private array $merging = [];

    public function __construct(
        private readonly Container $app,
        private readonly ModelDescriber $describer,
        private readonly SchemaCache $schema,
        private readonly Sameness $sameness,
    ) {
        $this->saving = new WeakMap;
        $this->logged = new WeakMap;
        $this->before = new WeakMap;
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
            throw InvalidConfiguration::noKey($model::class);
        }

        // These throw when the app requires a morph map and the class of the record or the user isn't in it.
        $model->getMorphClass();
        $this->by();
    }

    /**
     * Marks a save(), because increment() and decrement() fire the same events while they leave other changes unsaved.
     *
     * @param  Closure(): bool  $save
     */
    public function duringSave(Model $model, Closure $save): bool
    {
        $this->saving[$model] = false;

        try {
            return $save();
        } finally {
            unset($this->saving[$model]);
        }
    }

    /**
     * Before the listeners of an event run.
     */
    public function firing(string $event, Model $model): void
    {
        if ($event === 'updating') {
            // True only for the first one in a save(). Another one is from an increment() in a listener.
            $isSave = ($this->saving[$model] ?? null) === false;
            unset($this->saving[$model]);

            if ($isSave) {
                $this->saving[$model] = true;
            }
        }

        match ($event) {
            'creating', 'updating', 'deleting' => $this->prepare($model),
            'created', 'updated', 'deleted', 'restored' => $this->record(LogEvent::from($event), $model),
            default => null,
        };
    }

    /**
     * After the listeners of an event, which can have saved the record themselves.
     */
    public function fired(string $event, Model $model): void
    {
        if ($event === 'updating' || $event === 'deleting') {
            $this->readBefore($model);
        }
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
            'moved' => $result->moved,
            'leftBehind' => $result->leftBehind,
            'deleted' => $result->deleted,
            'retired' => $result->retired->value,
        ]);

        $retired = $other ?? (clone $kept)->setRawAttributes($otherBefore, true);
        $changes = $other === null ? [$this->values($retired, $otherBefore), []] : $this->differences($other, $otherBefore, $other->getAttributes());
        $this->write($retired, LogEvent::Merged, $changes, ['into' => LogValue::key($result->keptKey), 'retired' => $result->retired->value]);
    }

    private function record(LogEvent $event, Model $model): void
    {
        if (in_array($this->identify($model), $this->merging, true)) {
            return;
        }

        [$old, $new] = match ($event) {
            LogEvent::Created => [[], $this->values($model, $this->written($model, array_keys($model->getAttributes()), true))],
            LogEvent::Updated => $this->differences($model, $this->before[$model] ?? [], $this->written($model, array_keys($model->getChanges()), $this->saving[$model] ?? false)),
            // Not the attributes: they can hold a change that was never saved.
            LogEvent::Deleted => [$this->values($model, $this->before[$model] ?? []), []],
            default => [[], []],
        };

        if ($event === LogEvent::Updated) {
            $original = $model->getRawOriginal();
            $this->logged[$model] = [...$this->logged[$model] ?? [], ...array_map(fn (string $column): mixed => $original[$column] ?? null, array_combine(array_keys($new), array_keys($new)))];
        }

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
     * Eloquent brings the originals up to date only after the events, so in a listener that saves again they are too old.
     * Those columns are read from the database, before they change.
     */
    private function readBefore(Model $model): void
    {
        $original = $model->getRawOriginal();
        $logged = $this->logged[$model] ?? [];
        $isSave = $this->saving[$model] ?? false;
        $unsure = [];

        foreach ($this->fields($model) as $field) {
            $value = $original[$field->name] ?? null;
            $isTooOld = array_key_exists($field->name, $logged) && $logged[$field->name] === $value;
            // In a listener of "created" there are no originals yet. Outside a save(), what the model has may never be saved.
            $isNotLoaded = ($original === [] || ! $isSave) && ! array_key_exists($field->name, $original) && array_key_exists($field->name, $model->getAttributes());

            if ($isTooOld || $isNotLoaded || $this->isWorkedOut($value)) {
                $unsure[] = $field->name;
            }
        }

        try {
            $stored = $unsure === [] ? [] : $this->describer->storedValues($model, $unsure);
        } catch (CannotDescribe) {
            // The record is gone.
            $stored = [];
        }

        $this->before[$model] = [...array_diff_key($original, array_flip($unsure)), ...$stored];
    }

    /**
     * Whether the database or its driver makes another value of this.
     */
    private function isWorkedOut(mixed $value): bool
    {
        return $value instanceof Expression || $value instanceof DateTimeInterface;
    }

    /**
     * What was stored in these columns, where the model itself doesn't know that for sure.
     *
     * @param  list<array-key>  $columns
     * @return array<array-key, mixed>
     */
    private function written(Model $model, array $columns, bool $isSave): array
    {
        $values = array_intersect_key($model->getAttributes(), array_flip($columns));
        $unknown = [];

        foreach ($this->fields($model) as $field) {
            if (array_key_exists($field->name, $values) && (! $isSave || $this->isWorkedOut($values[$field->name]))) {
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
            try {
                $isEmpty = ! isset($stored[$field->name]) || $this->sameness->isEmpty($field, $this->cast($model, $field, $stored));
            } catch (Throwable) {
                $isEmpty = false;
            }

            if (! $isEmpty) {
                $values[$field->name] = $this->shown($model, $field, $stored);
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

            try {
                $isSame = $isKnown && $this->sameness->same($field, $this->cast($model, $field, $before), $this->cast($model, $field, $after), $model::class, $field->name);
            } catch (Throwable) {
                // The record is saved already, and a value that a rule or cast can't read is no reason to stop.
                $isSame = $before[$field->name] === $after[$field->name];
            }

            if (! $isSame) {
                $old += $isKnown ? [$field->name => $this->shown($model, $field, $before)] : [];
                $new[$field->name] = $this->shown($model, $field, $after);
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
     *
     * @param  array<array-key, mixed>  $stored
     */
    private function shown(Model $model, Field $field, array $stored): mixed
    {
        $value = $stored[$field->name] ?? null;
        $type = $model->getCasts()[$field->name] ?? null;
        $isEncrypted = is_string($type) && CastTypes::isEncrypted($type);

        if ($value === null || (is_string($type) && strtolower($type) === 'hashed')) {
            return $value === null ? null : 'a hashed value';
        }

        try {
            $cast = $this->cast($model, $field, $stored);
        } catch (Throwable) {
            // It can be plain text, from before the column was encrypted.
            return $isEncrypted ? 'a value that cannot be decrypted' : LogValue::of($value);
        }

        return LogValue::of($isEncrypted ? $value : $cast);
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
