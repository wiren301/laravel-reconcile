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
     * @param  bool  $isLocking  whether it is made inside apply(), where the checks lock what they read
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
        private bool $isLocking,
    ) {
        foreach ($keepOnly as $path => $reason) {
            if ($plan->choice($path) !== Choice::Keep) {
                throw InvalidPick::because($path, $reason);
            }
        }
    }

    /** @internal */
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
        )->writable();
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
     * Asks about fields, and about rows and a has-one that only the other record has. What can only be kept stays kept,
     * and paired rows keep their choice.
     *
     * @param  callable(Change): Choice  $decide
     */
    public function pickUsing(callable $decide): self
    {
        return $this->with(
            $this->plan->pickUsing(fn (Change $change): Choice => isset($this->keepOnly[$change->path()]) ? Choice::Keep : $decide($change)),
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
        [$movingRows, $stayingRows, $deletingRows] = $this->sortedRows();

        foreach ($this->rows as $row) {
            if ($row->kept !== null) {
                $paired[$row->relation][] = ['key' => $row->key, 'choice' => $this->choice($row->path)->value, 'changes' => new ChangeSet($inside[$row->path] ?? [])];
            }
        }

        foreach ($movingRows as $row) {
            $moving[$row->relation][] = $row->key;
        }

        foreach ($stayingRows as $row) {
            $staying[$row->relation][] = ['key' => $row->key, 'reason' => $row->reason()];
        }

        $taken = array_keys($fieldChoices, Choice::Take->value, true);
        $container = Container::getInstance();
        $locking = ['isLocking' => $this->isLocking];
        $linkInspector = $container->make(LinkInspector::class, $locking);
        $links = $linkInspector->inspect($this->keep, $this->other, $this->settings, $stayingRows, $deletingRows, $taken);
        $selfLinks = $container->make(SelfLinkInspector::class, $locking)->inspect($this->keep, $this->other, $this->settings, $movingRows, $deletingRows, $taken);
        $trashed = $container->make(TrashedRowInspector::class)->inspect($this->keep, $this->other, $this->rows);
        $overlaps = $container->make(OverlapInspector::class, $locking)->inspect($this->keep, $this->other, $this->settings, $movingRows, $stayingRows, $deletingRows);
        $uniques = $container->make(UniqueInspector::class, $locking)->inspect($this->keep, $this->other, $this->settings, $movingRows, $taken);

        // Notes stop nothing, so a merge doesn't look for these again while it holds its locks.
        $below = $this->isLocking ? [] : $container->make(RowsBelowInspector::class)
            ->inspect($this->keep, $this->other, $this->settings, [...$stayingRows, ...array_values(array_filter($deletingRows, fn (RelatedRow $row): bool => $row->isSoftDeleted()))]);

        $cleared = array_keys($uniques['moves']);
        $deletes = $container->make(DeletedRowInspector::class, $locking)->inspect($this->keep, $this->other, $this->settings, $movingRows, $deletingRows, $taken, $cleared);

        return new MergePreview(
            $fields,
            $fieldChoices,
            $moving,
            $staying,
            $paired,
            [...$links['conflicts'], ...$deletes, ...$trashed, ...$selfLinks, ...$overlaps, ...$uniques['conflicts'], ...$linkInspector->changedValues($this->keep, $this->other, $taken, $cleared)],
            [...$below, ...$links['notes']],
            $uniques['moves'],
        );
    }

    /**
     * Writes the merge, in one transaction. Stops with an exception and leaves everything as it was when one of the
     * records or their related rows changed since the plan was made, and when the preview is blocked.
     */
    public function apply(): MergeResult
    {
        return Container::getInstance()->make(ModelMergeWriter::class)
            ->write($this->keep, self::key($this->keep), self::key($this->other), $this->settings, $this->check(...));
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

    /**
     * Makes the plan again for the records as they are stored now.
     */
    private function check(Model $keep, Model $other): MergeWork
    {
        $container = Container::getInstance();
        $now = self::between(
            $keep,
            $other,
            $container->make(ModelDescriber::class),
            $container->make(Sameness::class),
            $container->make(PickPolicy::class),
            $this->fingerprint,
            isLocking: true,
        )->withPicks($this->picks());
        [$movingRows, $stayingRows, $deletingRows] = $now->sortedRows();
        $moving = $staying = $deleting = array_fill_keys(array_keys($now->settings->relations()), []);

        foreach ($movingRows as $row) {
            $moving[$row->relation][] = $row->storedKey();
        }

        foreach ($stayingRows as $row) {
            $staying[$row->relation][] = ['key' => $row->storedKey(), 'reason' => $row->reason()];
        }

        foreach ($deletingRows as $row) {
            $deleting[$row->relation][] = $row->storedKey();
        }

        $steps = $container->make(DeletedRowInspector::class, ['isLocking' => true])->steps($keep, $other, $now->settings, $movingRows, $deletingRows);

        return new MergeWork($keep, self::key($keep), $other, self::key($other), $now->settings, $now->preview(), $moving, $staying, $deleting, $steps);
    }

    /**
     * The rows that move, the ones that stay and the ones that are deleted.
     *
     * @return array{list<RelatedRow>, list<RelatedRow>, list<RelatedRow>}
     */
    private function sortedRows(): array
    {
        $moving = $staying = $deleting = [];

        foreach ($this->rows as $row) {
            match ($this->choice($row->path)) {
                Choice::Take => $moving[] = $row,
                Choice::Keep, Choice::Leave => $staying[] = $row,
                Choice::Delete => $deleting[] = $row,
            };
        }

        return [$moving, $staying, $deleting];
    }

    private static function between(Model $keep, Model $other, ModelDescriber $describer, Sameness $sameness, PickPolicy $policy, ?string $expected = null, bool $isLocking = false): self
    {
        $settings = $describer->settings($keep);
        self::guard($keep, $other, $settings);

        [$left, $right] = $describer->snapshotPair($keep, $other, $isLocking);
        $fingerprint = (new Fingerprint($describer, $sameness, $isLocking))->of($keep, $left, $other, $right);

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
            $isLocking,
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
            $isMarked = $markColumn !== null && StoredValue::of($record, $markColumn) !== null;

            if ($isMarked || StoredValue::isTrashed($record)) {
                throw CannotMerge::retired($keep::class, $keys[0], $keys[1], $side);
            }
        }

        $retiredIn = match ($settings->retirement() ?? Retire::SoftDelete) {
            Retire::Mark => $markColumn,
            Retire::SoftDelete => method_exists($keep, 'getDeletedAtColumn') ? $keep->getDeletedAtColumn() : throw CannotMerge::noRetirement($keep::class, ...$keys),
            Retire::Delete => null,
        };

        if (is_string($retiredIn) && ! ExactColumn::isWritable($retiredIn)) {
            throw CannotMerge::unwritableColumn($keep::class, $keys[0], $keys[1], $retiredIn, 'retire the other record another way');
        }

        foreach ($settings->relations() as $relation) {
            $link = RelationLists::resolve($keep, $relation->name);
            $column = RelationLists::recordKeyName($link);
            $linkColumn = RelationLists::place($keep, $relation->name)['column'];
            $connection = self::connection($link->getRelated());

            if ($column !== $keep->getKeyName()) {
                throw CannotMerge::linkedOnAnotherColumn($keep::class, $keys[0], $keys[1], $relation->name, $column);
            }

            // A JSON path is no name either, but Laravel finds the rows by it in the same place as it writes it.
            if (ExactColumn::isNumber($linkColumn)) {
                throw CannotMerge::unwritableColumn($keep::class, $keys[0], $keys[1], $linkColumn, sprintf('the relation %s links by it, so don\'t name that relation', $relation->name));
            }

            if (ConnectionName::withoutSuffix($connection) !== ConnectionName::withoutSuffix(self::connection($keep))) {
                throw CannotMerge::onAnotherConnection($keep::class, $keys[0], $keys[1], $relation->name, $connection);
            }
        }
    }

    /**
     * With every column of its table, and without the relations and counts the model always loads along.
     */
    private static function stored(Model $model, int|string|null $key): ?Model
    {
        return $key === null ? null : Container::getInstance()->make(RowReader::class)
            ->models($model->newModelQuery()->useWritePdo()->whereKey($key)->limit(1))[0] ?? null;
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
        return (new self($this->keep, $this->other, $this->settings, $plan, $this->rows, $pairedChoices, $this->keepOnly, $this->fingerprint, $this->isLocking))->writable();
    }

    /**
     * Not for a plan that is still to get its picks: they can keep the value that the pick policy takes.
     */
    private function writable(): self
    {
        foreach ($this->plan->changes() as $change) {
            $column = $change->path();

            if (count($change->segments) === 1 && $change->field->shape === null && ! ExactColumn::isWritable($column) && $this->plan->choice($column) === Choice::Take) {
                throw CannotMerge::unwritableColumn($this->keep::class, self::key($this->keep), self::key($this->other), $column, 'leave the column out with ignore(), or keep the value of the kept record there: with a pick policy, or with a pick on a plan that you have');
            }
        }

        return $this;
    }
}
