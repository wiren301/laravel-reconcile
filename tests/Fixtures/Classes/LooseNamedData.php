<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use IonDonos\Reconcile\Rules\IgnoreCase;

class LooseNamedData extends NamedData
{
    #[IgnoreCase]
    protected string $name;
}
