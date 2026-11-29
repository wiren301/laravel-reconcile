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

    private ?Retire $retirement = null;

    private ?string $markColumn = null;

    /**
     * @param  class-string  $class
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

    public function ignoreLink(string $table, string $column): self
    {
        $this->ignoredLinks[] = ['table' => $table, 'column' => $column];

        return $this;
    }

    public function retire(Retire $how, ?string $markColumn = null): self
    {
        if ($how === Retire::Mark && ($markColumn === null || $markColumn === '')) {
            throw CannotMerge::markColumnMissing($this->class);
        }

        $this->retirement = $how;
        $this->markColumn = $markColumn;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function ignored(): array
    {
        return $this->ignored;
    }

    /**
     * @return list<string>
     */
    public function included(): array
    {
        return $this->included;
    }

    /**
     * @return list<Rule>
     */
    public function rulesFor(string $column): array
    {
        return $this->rules[$column] ?? [];
    }

    /**
     * @return array<string, RelationSettings>
     */
    public function relations(): array
    {
        return $this->relations;
    }

    /**
     * @return list<array{table: string, column: string}>
     */
    public function ignoredLinks(): array
    {
        return $this->ignoredLinks;
    }

    public function retirement(): ?Retire
    {
        return $this->retirement;
    }

    public function markColumn(): ?string
    {
        return $this->markColumn;
    }
}
