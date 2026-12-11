<?php

namespace IonDonos\Reconcile;

use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Describers\Rebuilds;

final readonly class ObjectMerge
{
    /** @internal */
    public function __construct(private MergePlan $plan, private Rebuilds $rebuilds) {}

    public function changes(): ChangeSet
    {
        return $this->plan->changes();
    }

    public function choice(string $path): Choice
    {
        return $this->plan->choice($path);
    }

    public function pick(string $path, Choice $choice): self
    {
        return new self($this->plan->pick($path, $choice), $this->rebuilds);
    }

    /**
     * @param  callable(Change): Choice  $decide
     */
    public function pickUsing(callable $decide): self
    {
        return new self($this->plan->pickUsing($decide), $this->rebuilds);
    }

    /**
     * @return array<string, string>
     */
    public function picks(): array
    {
        return $this->plan->picks();
    }

    /**
     * @param  array<string, string>  $picks
     */
    public function withPicks(array $picks): self
    {
        return new self($this->plan->withPicks($picks), $this->rebuilds);
    }

    public function taken(): ChangeSet
    {
        return $this->plan->taken();
    }

    public function left(): ChangeSet
    {
        return $this->plan->left();
    }

    public function result(): object
    {
        return $this->rebuilds->rebuild($this->plan);
    }
}
