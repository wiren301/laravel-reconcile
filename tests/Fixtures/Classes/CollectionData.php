<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use Illuminate\Support\Collection;

final class CollectionData
{
    public function __construct(
        /** @var Collection<int, OrderData> */
        public Collection $orders,
    ) {}
}
