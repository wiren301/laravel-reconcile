<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use IonDonos\Reconcile\Attributes\Key;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

final class OrderInfo extends Data
{
    public function __construct(#[Key] public int $id, public string $status, public string|Optional $note) {}
}
