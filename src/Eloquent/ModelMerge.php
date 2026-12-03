<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\Diff;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Core\PickPolicy;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Exceptions\InvalidPick;
use IonDonos\Reconcile\Exceptions\StaleMerge;

final readonly class ModelMerge
{
    /**
     * @param  Model  $keep  as stored when the plan was made, never the instance that was passed
     * @param  Model  $other  the same
     * @param  list<RelatedRow>  $rows  every row of the other record in a named relation
     * @param  array<string, Choice>  $pairedChoices  the path of each paired row to Leave or Delete
     * @param  array<string, string>  $keepOnly  the paths that allow no other choice than Keep, and why
     */
    private function __construct(
        private Model $keep,
        private Model $other,
        private Reconciliation $settings,
        private MergePlan $plan,
        private array $rows,
        private array $pairedChoices,
        private array $keepOnly,
        private string $fingerprint,
    ) {
        foreach ($keepOnly as $path => $reason) {
            if ($plan->choice($path) !== Choice::Keep) {
                throw InvalidPick::because($path, $reason);
            }
        }
    }

    public static function plan(Model $keep, Model $other, ModelDescriber $describer, Sameness $sameness, PickPolicy $policy): self
    {
        $keepKey = ModelDescriber::keyOf($keep);
        $otherKey = ModelDescriber::keyOf($other);

        if ($keep::class !== $other::class) {
            throw CannotMerge::differentClasses($keep::class, $keepKey, $other::class, $otherKey);
        }

        if (self::connection($keep) !== self::connection($other)) {
            throw CannotMerge::differentConnections($keep::class, $keepKey, $otherKey);
        }

        return self::between(
            ($keep->exists ? self::stored($keep, $keepKey) : null) ?? throw CannotMerge::notStored($keep::class, $keepKey, $otherKey, 'kept'),
            ($other->exists ? self::stored($other, $otherKey) : null) ?? throw CannotMerge::notStored($keep::class, $keepKey, $otherKey, 'other'),
            $describer,
            $sameness,
            $policy,
        );
    }

    /**
     * Rebuilds a plan from toArray(), from the records as they are stored now. The array is trusted input: keep it on
     * the server or sign it, and check yourself who may merge these records. The fingerprint only detects stale data,
     * it doesn't prove where the array came from.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $container = Container::getInstance();
        $plan = MergeData::read($data, $container);
        $model = (new $plan->class)->setConnection($plan->connection);

        return self::between(
            self::stored($model, $plan->keep) ?? throw CannotMerge::notStored($plan->class, $plan->keep, $plan->other, 'kept'),
            self::stored($model, $plan->other) ?? throw CannotMerge::notStored($plan->class, $plan->keep, $plan->other, 'other'),
            $container->make(ModelDescriber::class),
            $container->make(Sameness::class),
            $container->make(PickPolicy::class),
            $plan->fingerprint,
        )->withPicks($plan->picks);
    }

    public function changes(): ChangeSet
    {
        return $this->plan->changes();
    }

    public function choice(string $path): Choice
    {
        return $this->pairedChoices[$path] ?? $this->plan->choice($path);
    }

    public function pick(string $path, Choice $choice): self
    {
        return $this->withPicks([$path => $choice->value]);
    }

    /**
     * Asks about fields, rows only one record has and a has-one only one record has. Paired rows keep their choice.
     *
     * @param  callable(Change): Choice  $decide
     */
    public function pickUsing(callable $decide): self
    {
        return $this->with(
            $this->plan->pickUsing(fn (Change $change): Choice => RelatedRow::isInside($change) ? Choice::Keep : $decide($change)),
            $this->pairedChoices,
        );
    }

    /**
     * @return array<string, string>
     */
    public function picks(): array
    {
        return $this->plan->picks() + array_map(fn (Choice $choice): string => $choice->value, $this->pairedChoices);
    }

    /**
     * @param  array<array-key, mixed>  $picks  path to choice, as picks() gives them
     */
    public function withPicks(array $picks): self
    {
        $pairedChoices = $this->pairedChoices;

        foreach (array_intersect_key($picks, $pairedChoices) as $path => $value) {
            $path = (string) $path;
            $choice = Choice::read($value, $path);

            if ($choice !== Choice::Leave && $choice !== Choice::Delete) {
                throw InvalidPick::because($path, sprintf('%s is not allowed for a row both records have, only leave or delete', $choice->value));
            }

            $pairedChoices[$path] = $choice;
        }

        return $this->with($this->plan->withPicks(array_diff_key($picks, $pairedChoices)), $pairedChoices);
    }

    public function preview(): MergePreview
    {
        $fields = $this->plan->changes()->filter(fn (Change $change): bool => count($change->segments) === 1 && $change->field->shape === null);
        $fieldChoices = [];

        foreach ($fields as $change) {
            $fieldChoices[$change->path()] = $this->plan->choice($change->path())->value;
        }

        $inside = [];

        foreach ($this->plan->changes() as $change) {
            if (RelatedRow::isInside($change)) {
                $inside[Change::render(array_slice($change->segments, 0, -1))][] = $change;
            }
        }

        $relations = array_filter($this->plan->keep->shape->fields, fn (Field $field): bool => $field->shape !== null);
        $moving = $staying = $paired = array_fill_keys(array_map(fn (Field $field): string => $field->name, $relations), []);
        $movingRows = $stayingRows = $deletingRows = [];

        foreach ($this->rows as $row) {
            $choice = $this->choice($row->path);

            if ($row->kept !== null) {
                $paired[$row->relation][] = ['key' => $row->key, 'choice' => $choice->value, 'changes' => new ChangeSet($inside[$row->path] ?? [])];
            }

            if ($choice === Choice::Take) {
                $moving[$row->relation][] = $row->key;
                $movingRows[] = $row;
            } elseif ($choice !== Choice::Delete) {
                $staying[$row->relation][] = ['key' => $row->key, 'reason' => $row->kept === null ? 'picked' : 'paired'];
                $stayingRows[] = $row;
            } else {
                $deletingRows[] = $row;
            }
        }

        $taken = array_keys($fieldChoices, Choice::Take->value, true);
        $container = Container::getInstance();
        $linkInspector = $container->make(LinkInspector::class);
        $links = $linkInspector->inspect($this->keep, $this->other, $this->settings, $stayingRows, $deletingRows, $taken);
        $selfLinks = $container->make(SelfLinkInspector::class)->inspect($this->keep, $this->other, $this->settings, $movingRows, $deletingRows, $taken);
        $uniques = $container->make(UniqueInspector::class)->inspect($this->keep, $this->other, $this->settings, $movingRows, $taken);

        return new MergePreview(
            $fields,
            $fieldChoices,
            $moving,
            $staying,
            $paired,
            [...$links['conflicts'], ...$selfLinks, ...$uniques['conflicts'], ...$linkInspector->changedValues($this->keep, $this->other, $taken, array_keys($uniques['moves']))],
            $links['notes'],
            $uniques['moves'],
        );
    }

    /**
     * What the plan was made against; picks don't change it.
     */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * @return array{class: class-string, connection: string, keep: int|string, other: int|string, fingerprint: string, picks: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'class' => $this->keep::class,
            'connection' => self::connection($this->keep),
            'keep' => self::key($this->keep),
            'other' => self::key($this->other),
            'fingerprint' => $this->fingerprint,
            'picks' => $this->picks(),
        ];
    }

    private static function between(Model $keep, Model $other, ModelDescriber $describer, Sameness $sameness, PickPolicy $policy, ?string $expected = null): self
    {
        $settings = $describer->settings($keep);
        self::guard($keep, $other, $settings);

        [$left, $right] = $describer->snapshotPair($keep, $other);
        $fingerprint = (new Fingerprint($describer, $sameness))->of($keep, $left, $other, $right);

        // Before the diff: what changed can be the very thing the diff stops on, such as a second row with the same key.
        if ($expected !== null && $expected !== $fingerprint) {
            throw StaleMerge::for($keep::class, self::key($keep), self::key($other));
        }

        $changes = (new Diff($sameness))->between($left, $right);
        $rows = RelatedRow::between($left, $right, $sameness);
        $pairedChoices = [];

        foreach ($rows as $row) {
            if ($row->kept !== null) {
                $pairedChoices[$row->path] = match ($settings->relations()[$row->relation]->shared) {
                    Shared::Leave => Choice::Leave,
                    Shared::Delete => Choice::Delete,
                };
            }
        }

        return new self(
            $keep,
            $other,
            $settings,
            MergePlan::make($left, $right, $changes, self::outsideRelatedRows($policy), $sameness),
            $rows,
            $pairedChoices,
            self::keepOnly($changes),
            $fingerprint,
        );
    }

    private static function guard(Model $keep, Model $other, Reconciliation $settings): void
    {
        $keys = [self::key($keep), self::key($other)];
        $markColumn = $settings->markColumn();

        if ($keys[0] === $keys[1]) {
            throw CannotMerge::sameRecord($keep::class, ...$keys);
        }

        foreach (['kept' => $keep, 'other' => $other] as $side => $record) {
            $isTrashed = method_exists($record, 'trashed') && $record->trashed();
            $isMarked = $markColumn !== null && ($record->getAttributes()[$markColumn] ?? null) !== null;

            if ($isTrashed || $isMarked) {
                throw CannotMerge::retired($keep::class, $keys[0], $keys[1], $side);
            }
        }

        if (($settings->retirement() ?? Retire::SoftDelete) === Retire::SoftDelete && ! method_exists($keep, 'getDeletedAtColumn')) {
            throw CannotMerge::noRetirement($keep::class, ...$keys);
        }

        foreach ($settings->relations() as $relation) {
            $column = RelationLists::recordKeyName(RelationLists::resolve($keep, $relation->name));

            if ($column !== $keep->getKeyName()) {
                throw CannotMerge::linkedOnAnotherColumn($keep::class, $keys[0], $keys[1], $relation->name, $column);
            }
        }
    }

    /**
     * As fresh() reads it, without the relations and counts the model always loads along.
     */
    private static function stored(Model $model, int|string|null $key): ?Model
    {
        return $key === null ? null : $model->newModelQuery()->useWritePdo()->whereKey($key)->first();
    }

    private static function key(Model $stored): int|string
    {
        return ModelDescriber::keyOf($stored) ?? throw CannotDescribe::field($stored::class, $stored->getKeyName(), 'the record has no key');
    }

    private static function connection(Model $model): string
    {
        return $model->getConnection()->getName() ?? '';
    }

    private static function outsideRelatedRows(PickPolicy $policy): PickPolicy
    {
        return new readonly class($policy) implements PickPolicy
        {
            public function __construct(private PickPolicy $policy) {}

            public function choose(Change $change, Sameness $sameness): Choice
            {
                return RelatedRow::isInside($change) ? Choice::Keep : $this->policy->choose($change, $sameness);
            }
        };
    }

    /**
     * @return array<string, string>
     */
    private static function keepOnly(ChangeSet $changes): array
    {
        $reasons = [];

        foreach ($changes as $change) {
            if (RelatedRow::isInside($change)) {
                $reasons[$change->path()] = "release 1 doesn't write inside related rows";
            } elseif ($change->field->type === FieldType::Record && $change->new === null) {
                $reasons[$change->path()] = 'the other record has none to take';
            }
        }

        return $reasons;
    }

    /**
     * @param  array<string, Choice>  $pairedChoices
     */
    private function with(MergePlan $plan, array $pairedChoices): self
    {
        return new self($this->keep, $this->other, $this->settings, $plan, $this->rows, $pairedChoices, $this->keepOnly, $this->fingerprint);
    }
}
