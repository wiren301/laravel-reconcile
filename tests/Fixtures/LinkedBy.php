<?php

namespace IonDonos\Reconcile\Tests\Fixtures;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A custom relation class that links its rows in its own way.
 *
 * @template TRelated of Model
 * @template TParent of Model
 *
 * @extends HasMany<TRelated, TParent>
 */
class LinkedBy extends HasMany
{
    /**
     * @param  Builder<TRelated>  $query
     * @param  TParent  $parent
     */
    public function __construct(Builder $query, Model $parent, string $foreignKey, string $localKey, private readonly Closure $link)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);
    }

    public function addConstraints(): void
    {
        ($this->link)($this->query);
    }
}
