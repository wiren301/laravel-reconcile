<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class KeylessListData
{
    public function __construct(
        /** @var list<AddressData> */
        public array $items,
    ) {}
}
