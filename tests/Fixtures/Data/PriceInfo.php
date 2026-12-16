<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Dto;

final class PriceInfo extends Dto
{
    public ?string $currency = null;

    public function __construct(#[WithCast(CentsCast::class)] public int $cents) {}
}
