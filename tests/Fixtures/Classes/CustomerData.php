<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

use DateTimeImmutable;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Tests\Fixtures\Status;

final class CustomerData
{
    /**
     * @param  list<OrderData>  $orders
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        public string $name,
        #[IgnoreCase]
        public ?string $email,
        public ?int $age,
        public ?AddressData $address,
        public array $orders,
        public array $tags,
        public ?Status $status,
        public ?DateTimeImmutable $bornOn,
        public array $settings,
    ) {}
}
