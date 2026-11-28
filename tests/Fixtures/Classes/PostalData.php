<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use IonDonos\Reconcile\Attributes\Key;

final class PostalData
{
    public function __construct(#[Key] public string $country, #[Key] public string $zip, public ?string $note) {}
}
