<?php

namespace IonDonos\Reconcile\Rules;

use Attribute;
use IonDonos\Reconcile\Core\Rule;
use IonDonos\Reconcile\Exceptions\MissingPackage;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class Phone implements Rule
{
    public function __construct(private string $region)
    {
        if (! class_exists(PhoneNumberUtil::class)) {
            throw MissingPackage::for('giggsey/libphonenumber-for-php', 'Phone');
        }
    }

    public function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($value, $this->region);
        } catch (NumberParseException) {
            return $value;
        }

        if (! $util->isPossibleNumber($number)) {
            return $value;
        }

        // E.164 leaves the extension out, and two people at one company differ in nothing else.
        return $util->format($number, PhoneNumberFormat::E164).($number->hasExtension() ? ';ext='.$number->getExtension() : '');
    }
}
