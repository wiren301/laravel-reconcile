<?php

use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\BasketData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NetPriceData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PriceData;

function takeAmount(PriceData $keep, PriceData $other): PriceData
{
    return Reconcile::merge(new BasketData($keep), new BasketData($other))->pick('price.amount', Choice::Take)->result()->price;
}

it('builds an object of a class that extends the declared one and has a constructor of its own', function () {
    expect(takeAmount(new NetPriceData(1), new NetPriceData(2)))->toEqual(new NetPriceData(2));
});

it('keeps what only the class of the object itself has', function () {
    $price = fn (int $amount, string $label, string $shop) => new class($amount, 'EUR', $label, $shop) extends PriceData
    {
        public string $shop = '';

        public function __construct(int $amount, string $currency, public string $label, string $shop)
        {
            parent::__construct($amount, $currency);
            $this->shop = $shop;
        }
    };
    expect(takeAmount($price(1, 'sale', 'web'), $price(2, 'full', 'store')))->toEqual($price(2, 'sale', 'web'));
});

it('refuses to build an object whose constructor asks for something it does not keep', function () {
    $price = fn (int $amount) => new class($amount, 21) extends PriceData
    {
        public function __construct(int $amount, int $percentage)
        {
            parent::__construct($amount, 'EUR');
        }
    };
    expect(fn () => takeAmount($price(1), $price(2)))->toThrow(CannotDescribe::class, 'cannot describe percentage, its constructor asks for it');
});

it('refuses to build an object whose constructor changes the value it gets', function () {
    $price = fn (int $amount) => new class($amount) extends PriceData
    {
        public function __construct(int $amount)
        {
            parent::__construct($amount * 2, 'EUR');
        }
    };
    expect(fn () => takeAmount($price(1), $price(2)))->toThrow(CannotDescribe::class, 'cannot describe amount');
});
