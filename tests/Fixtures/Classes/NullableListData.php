<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class NullableListData
{
    public function __construct(
        /** @var list<OrderData>|null */
        public ?array $items,
    ) {}
}
