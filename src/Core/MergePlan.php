<?php

namespace IonDonos\Reconcile\Core;

use IonDonos\Reconcile\Exceptions\InvalidPick;

final class MergePlan
{
    /**
     * @param  array<string, Choice>  $choices
     */
    private function __construct(
        public readonly Snapshot $keep,
        public readonly Snapshot $other,
        private readonly ChangeSet $changes,
        private readonly array $choices,
    ) {}

    /** @internal */
    public static function make(Snapshot $keep, Snapshot $other, ChangeSet $changes, PickPolicy $policy, Sameness $sameness): self
    {
        $choices = [];

        foreach ($changes as $change) {
            $choice = $policy->choose($change, $sameness);
            self::guard($change, $choice);
            $choices[$change->path()] = $choice;
        }

        return new self($keep, $other, $changes, $choices);
    }

    public function changes(): ChangeSet
    {
        return $this->changes;
    }

    public function choice(string $path): Choice
    {
        return $this->choices[$path] ?? throw InvalidPick::because($path, 'no such change');
    }

    /** @internal */
    public function pick(string $path, Choice $choice): self
    {
        $change = $this->changes->find($path) ?? throw InvalidPick::because($path, 'no such change');
        self::guard($change, $choice);

        $choices = $this->choices;
        $choices[$path] = $choice;

        return new self($this->keep, $this->other, $this->changes, $choices);
    }

    /**
     * Doesn't ask about an item that only the kept side has, as that can only be kept.
     *
     * @param  callable(Change): Choice  $decide
     *
     * @internal
     */
    public function pickUsing(callable $decide): self
    {
        $choices = $this->choices;

        foreach ($this->changes as $change) {
            if ($change->kind === ChangeKind::Removed) {
                continue;
            }

            $choice = $decide($change);
            self::guard($change, $choice);
            $choices[$change->path()] = $choice;
        }

        return new self($this->keep, $this->other, $this->changes, $choices);
    }

    /**
     * @return array<string, string>
     */
    public function picks(): array
    {
        return array_map(fn (Choice $choice): string => $choice->value, $this->choices);
    }

    /**
     * @param  array<array-key, mixed>  $picks  path to choice, as picks() gives them
     *
     * @internal
     */
    public function withPicks(array $picks): self
    {
        $changes = [];

        foreach ($this->changes as $change) {
            $changes[$change->path()] = $change;
        }

        $choices = $this->choices;

        foreach ($picks as $path => $value) {
            $path = (string) $path;
            $change = $changes[$path] ?? throw InvalidPick::because($path, 'no such change');
            $choice = Choice::read($value, $path);
            self::guard($change, $choice);
            $choices[$path] = $choice;
        }

        return new self($this->keep, $this->other, $this->changes, $choices);
    }

    public function taken(): ChangeSet
    {
        return $this->changes->filter(fn (Change $change): bool => $this->choices[$change->path()] === Choice::Take);
    }

    public function left(): ChangeSet
    {
        return $this->changes->filter(fn (Change $change): bool => in_array($this->choices[$change->path()], [Choice::Keep, Choice::Leave], true));
    }

    private static function guard(Change $change, Choice $choice): void
    {
        $allowed = match ($change->kind) {
            ChangeKind::Changed => [Choice::Keep, Choice::Take],
            ChangeKind::Added => [Choice::Take, Choice::Leave],
            ChangeKind::Removed => [Choice::Keep],
        };

        if (! in_array($choice, $allowed, true)) {
            throw InvalidPick::because($change->path(), sprintf('%s is not allowed for a %s change', $choice->value, $change->kind->value));
        }
    }
}
