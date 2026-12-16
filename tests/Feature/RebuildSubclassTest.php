<?php

use Illuminate\Support\Collection;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\BasketData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NetPriceData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PriceData;
use Spatie\LaravelData\Data;

function takeAmount(PriceData $keep, PriceData $other): PriceData
{
    return Reconcile::merge(new BasketData($keep), new BasketData($other))->pick('price.amount', Choice::Take)->result()->price;
}

it('builds an object of a class that extends the declared one and has a constructor of its own', function () {
    expect(takeAmount(new NetPriceData(1), new NetPriceData(2)))->toEqual(new NetPriceData(2));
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

it('refuses to build an object whose constructor changes a promoted value', function () {
    $make = fn (string $name, int $cents) => new class($name, $cents)
    {
        public function __construct(public string $name, public int $cents)
        {
            $this->cents = $cents * 100;
        }
    };
    $merge = Reconcile::merge($make('Jan', 5), $make('Piet', 5))->pick('name', Choice::Take);
    expect(fn () => $merge->result())->toThrow(CannotDescribe::class, 'cannot describe cents, a new object does not get the value it is built with');
});

it('refuses to build an object whose constructor changes an array it gets', function (Closure $make) {
    $merge = Reconcile::merge($make('Jan'), $make('Piet'))->pick('name', Choice::Take);
    expect(fn () => $merge->result())->toThrow(CannotDescribe::class, 'cannot describe more, a new object does not get the value it is built with');
})->with([
    'the values' => [fn (string $name) => new class($name, ['on' => 'a'])
    {
        /** @param  array<string, string>  $more */
        public function __construct(public string $name, public array $more)
        {
            $this->more = array_map(fn (string $value): string => $value.'!', $more);
        }
    }],
    'the keys' => [fn (string $name) => new class($name, ['on' => 'a'])
    {
        /** @param  array<string, string>  $more */
        public function __construct(public string $name, public array $more)
        {
            $this->more = array_combine(array_map(fn (string $key): string => $key.'!', array_keys($more)), $more);
        }
    }],
]);

it('refuses to build an object whose constructor does not ask for a value that is taken', function () {
    $holder = fn (int $raise) => new FeeHolder((new FixedFeeData)->raise($raise));
    $merge = Reconcile::merge($holder(1), $holder(2))->pick('fee.amount', Choice::Take);
    expect(fn () => $merge->result())->toThrow(CannotDescribe::class, 'cannot describe amount, a new object does not get the value it is built with');
});

it('builds an object whose constructor makes an equal value of what it gets', function () {
    $make = fn (string $name) => new class($name, new DateTimeImmutable('2026-01-01 12:00+01:00'), ['on' => new DateTimeImmutable('2026-01-02')])
    {
        /** @param  array<string, mixed>  $more */
        public function __construct(public string $name, public DateTimeImmutable $at, public array $more)
        {
            $this->at = $at->setTimezone(new DateTimeZone('UTC'));
            $this->more = array_map(fn (DateTimeImmutable $date) => clone $date, $more);
        }
    };
    expect(Reconcile::merge($make('Jan'), $make('Piet'))->pick('name', Choice::Take)->result())->toEqual($make('Piet'));
});

describe('an object that cannot be built from its values', function () {
    it('gives an error of the package, with the PHP error in it', function (object $keep, object $other, string $pick) {
        expect(fn () => Reconcile::merge($keep, $other)->pick($pick, Choice::Take)->result())->toThrow(function (CannotDescribe $e) use ($keep) {
            expect($e->getMessage())->toContain($keep::class, 'a new object cannot be built from its values')
                ->and($e->getPrevious())->not->toBeNull();
        });
    })->with([
        'the constructor takes another type' => [fn () => new OtherTypeInfo('Jan', ['a']), fn () => new OtherTypeInfo('Piet', ['a']), 'name'],
        'the constructor takes the items one by one' => [fn () => new SpreadInfo('Jan', new OrderData(1, 'open')), fn () => new SpreadInfo('Piet', new OrderData(1, 'open')), 'name'],
        'the constructor is private' => [fn () => PrivateConstructorData::make('Jan'), fn () => PrivateConstructorData::make('Piet'), 'name'],
        'the list has a constructor of its own' => [
            fn () => new OwnListData(new OwnList('orders', [new OrderData(1, 'open')])),
            fn () => new OwnListData(new OwnList('orders', [new OrderData(1, 'paid')])),
            'orders[1].status',
        ],
    ]);
});

final class OtherTypeInfo extends Data
{
    /** @var Collection<int, string> */
    public Collection $tags;

    public function __construct(public string $name, array $tags)
    {
        $this->tags = new Collection($tags);
    }
}

final class SpreadInfo extends Data
{
    /** @var list<OrderData> */
    public array $orders;

    public function __construct(public string $name, OrderData ...$orders)
    {
        $this->orders = $orders;
    }
}

final class PrivateConstructorData
{
    private function __construct(public string $name) {}

    public static function make(string $name): self
    {
        return new self($name);
    }
}

final class OwnList extends Collection
{
    public function __construct(string $name = '', array $items = [])
    {
        parent::__construct($items);
    }
}

final class OwnListData
{
    /** @param  OwnList<int, OrderData>  $orders */
    public function __construct(public OwnList $orders) {}
}

class FeeData
{
    public function __construct(protected int $amount) {}
}

final class FixedFeeData extends FeeData
{
    public function __construct()
    {
        parent::__construct(1);
    }

    public function raise(int $raise): self
    {
        $this->amount += $raise;

        return $this;
    }
}

final class FeeHolder
{
    public function __construct(public FeeData $fee) {}
}
