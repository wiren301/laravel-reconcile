<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data\Parity;

use DateTimeImmutable;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Tests\Fixtures\Status;
use Spatie\LaravelData\Data;

final class CustomerRecord extends Data
{
    /**
     * @param  array<string, mixed>|null  $settings
     * @param  list<OrderRecord>  $orders
     * @param  list<AddressRecord>  $addresses
     * @param  list<TagLink>  $tags
     */
    public function __construct(
        public string $name,
        public ?string $nickname,
        #[IgnoreCase]
        public ?string $email,
        public ?string $phone,
        public bool $vip,
        public ?Status $status,
        public ?DateTimeImmutable $born_on,
        public ?array $settings,
        public ?string $private_note,
        public ?int $merged_into_id,
        public array $orders,
        public array $addresses,
        public array $tags,
        public ?ProfileRecord $profile,
    ) {}
}
