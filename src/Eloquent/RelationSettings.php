<?php

namespace IonDonos\Reconcile\Eloquent;

final readonly class RelationSettings
{
    /**
     * @param  list<string>|null  $pairOn
     */
    public function __construct(
        public string $name,
        public ?array $pairOn,
        public Shared $shared,
        public bool $rowByRow,
    ) {}
}
