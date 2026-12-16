<?php

namespace IonDonos\Reconcile\Log;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Eloquent\CastTypes;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\SchemaCache;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use Throwable;

/**
 * Makes the entries of models that use LogsChanges.
 *
 * @internal
 */
final class ChangeRecorder
{
    private const TRAITS_OF_SPATIE = ['Spatie\Activitylog\Models\Concerns\LogsActivity', 'Spatie\Activitylog\Traits\LogsActivity'];

    public function __construct(
        private readonly Container $app,
        private readonly ModelDescriber $describer,
        private readonly SchemaCache $schema,
        private readonly Sameness $sameness,
    ) {}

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

    public function record(LogEvent $event, Model $model): void
    {
        [$old, $new] = match ($event) {
            LogEvent::Updated => $this->differences($model, $model->getRawOriginal(), $model->getAttributes(), array_keys($model->getChanges())),
            default => [[], []],
        };

        if ($event === LogEvent::Updated && $new === []) {
            return;
        }

        $this->app->make(ChangeLog::class)->write($model, new LogEntry($event, $old, $new, Carbon::now()->toDateTimeImmutable(), $this->by()));
    }

    /**
     * @param  array<array-key, mixed>  $before  as stored
     * @param  array<array-key, mixed>  $after  as stored
     * @param  list<array-key>  $columns
     * @return array{array<string, mixed>, array<string, mixed>} the old and the new values, by column
     */
    private function differences(Model $model, array $before, array $after, array $columns): array
    {
        $old = $new = [];
        $columns = array_flip($columns);

        foreach ($this->describer->columnFields($model) as $field) {
            if (! isset($columns[$field->name])) {
                continue;
            }

            [$from, $to] = [$before[$field->name] ?? null, $after[$field->name] ?? null];

            try {
                $castFrom = $this->cast($model, $field, $before);
                $castTo = $this->cast($model, $field, $after);
                $isSame = $this->sameness->same($field, $castFrom, $castTo, $model::class, $field->name);

                if (! $this->isEncrypted($model, $field)) {
                    [$from, $to] = [$castFrom, $castTo];
                }
            } catch (Throwable) {
                // The record is saved already, and a value that a rule or cast can't read is no reason to stop.
                $isSame = $from === $to;
            }

            if (! $isSame) {
                $old[$field->name] = LogValue::of($from);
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

    private function isEncrypted(Model $model, Field $field): bool
    {
        $cast = $model->getCasts()[$field->name] ?? null;

        return is_string($cast) && CastTypes::isEncrypted($cast);
    }

    /**
     * @return array{type: string, id: int|string}|null
     */
    private function by(): ?array
    {
        $user = $this->app->bound(Auth::class) ? $this->app->make(Auth::class)->guard()->user() : null;
        $id = $user?->getAuthIdentifier();

        return $user !== null && (is_int($id) || is_string($id)) ? ['type' => $this->typeOf($user), 'id' => $id] : null;
    }

    private function typeOf(Authenticatable $user): string
    {
        return $user instanceof Model ? $user->getMorphClass() : $user::class;
    }
}
