<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

final class UnpromotedData
{
    public string $value;

    public function __construct(string $value)
    {
        $this->value = $value;
    }
}
