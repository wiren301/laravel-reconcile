<?php

namespace IonDonos\Reconcile\Eloquent;

use IonDonos\Reconcile\Core\Rule;
use IonDonos\Reconcile\Exceptions\CannotMerge;

final class Reconciliation
{
    /** @var list<string> */
    private array $ignored = [];

    /** @var list<string> */
    private array $included = [];

    /** @var array<string, list<Rule>> */
    private array $rules = [];

    /** @var array<string, RelationSettings> */
    private array $relations = [];

    /** @var list<array{table: string, column: string}> */
    private array $ignoredLinks = [];

    /** @var list<string> */
    private array $ignoredUniques = [];

    private ?Retire $retirement = null;

    private ?string $markColumn = null;

    /**
     * @param  class-string  $class
     *
     * @internal
     */
    public function __construct(private readonly string $class) {}

    public function ignore(string ...$columns): self
    {
        $this->ignored = [...$this->ignored, ...array_values($columns)];

        return $this;
    }

    public function include(string ...$columns): self
    {
        $this->included = [...$this->included, ...array_values($columns)];

        return $this;
    }

    public function rule(string $column, Rule ...$rules): self
    {
        $this->rules[$column] = [...($this->rules[$column] ?? []), ...array_values($rules)];

        return $this;
    }

    /**
     * @param  list<string>|null  $pairOn
     */
    public function relation(string $name, ?array $pairOn = null, Shared $shared = Shared::Leave, bool $rowByRow = false): self
    {
        $this->relations[$name] = new RelationSettings($name, $pairOn, $shared, $rowByRow);

        return $this;
    }

    /**
     * Leaves the rows behind a foreign key where they are, by the names a conflict or note gives it. A table without the
     * connection's prefix, or with a dot in its name, goes in double quotes there: ignoreLink('"old.files"', 'vendor_id').
     */
    public function ignoreLink(string $table, string $column): self
    {
        $this->ignoredLinks[] = ['table' => $table, 'column' => $column];

        return $this;
    }

    /**
     * Leaves unique indexes out of the checks of a merge, by the name the database gives them: on the model's own
     * table, a related table or a pivot table. Meant for an index on part of the rows or on an expression, which looks
     * like a plain one from here. If a merge does break an ignored index, the database refuses it.
     */
    public function ignoreUnique(string ...$indexes): self
    {
        $this->ignoredUniques = [...$this->ignoredUniques, ...array_values($indexes)];

        return $this;
    }

    /**
     * @param  string|null  $markColumn  only for Retire::Mark, which writes the key of the kept record in it
     */
    public function retire(Retire $how, ?string $markColumn = null): self
    {
        if ($how === Retire::Mark && ($markColumn === null || $markColumn === '')) {
            throw CannotMerge::markColumnMissing($this->class);
        }

        if ($how !== Retire::Mark && $markColumn !== null) {
            throw CannotMerge::markColumnUnused($this->class, $how->name);
        }

        $this->retirement = $how;
        $this->markColumn = $markColumn;

        return $this;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function ignored(): array
    {
        return $this->ignored;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function included(): array
    {
        return $this->included;
    }

    /**
     * @return list<Rule>
     *
     * @internal
     */
    public function rulesFor(string $column): array
    {
        return $this->rules[$column] ?? [];
    }

    /**
     * @return array<string, RelationSettings>
     *
     * @internal
     */
    public function relations(): array
    {
        return $this->relations;
    }

    /**
     * @return list<array{table: string, column: string}>
     *
     * @internal
     */
    public function ignoredLinks(): array
    {
        return $this->ignoredLinks;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function ignoredUniques(): array
    {
        return $this->ignoredUniques;
    }

    /** @internal */
    public function retirement(): ?Retire
    {
        return $this->retirement;
    }

    /** @internal */
    public function markColumn(): ?string
    {
        return $this->markColumn;
    }
}
