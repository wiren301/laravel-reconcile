<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData as Order;

final class AliasedListData
{
    public function __construct(
        /** @var list<Order> */
        public array $orders,
    ) {}
}
