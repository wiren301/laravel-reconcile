<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class ParamDocData
{
    /**
     * @param  list<OrderData>  $orders
     */
    public function __construct(public array $orders) {}
}
