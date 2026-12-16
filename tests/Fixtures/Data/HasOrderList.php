<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use IonDonos\Reconcile\Tests\Fixtures\Data\OrderInfo as Order;

trait HasOrderList
{
    /** @var Order[] */
    public array $orders = [];
}
