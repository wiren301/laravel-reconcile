<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use IonDonos\Reconcile\Rules\IgnoreCase;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

/**
 * One of each kind of property that only a Data class has.
 */
final class ContactInfo extends Data
{
    #[Computed]
    public string $label;

    public string|Optional $note;

    public ?int $age = null;

    public function __construct(
        public string $name,
        #[IgnoreCase]
        public string|Optional|null $email,
        #[MapName('phone_number')]
        public string|Optional $phone,
        public Lazy|AddressInfo|null $address = null,
        #[Hidden]
        public string $token = 'none',
    ) {
        $this->label = strtoupper($name);
    }
}
