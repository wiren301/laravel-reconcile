<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes\Parity;

use IonDonos\Reconcile\Attributes\Key;

final class TagLink
{
    public function __construct(#[Key] public int $tag_id, public ?string $role) {}
}
