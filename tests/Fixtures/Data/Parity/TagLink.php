<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data\Parity;

use IonDonos\Reconcile\Attributes\Key;
use Spatie\LaravelData\Data;

final class TagLink extends Data
{
    public function __construct(#[Key] public int $tag_id, public ?string $role) {}
}
