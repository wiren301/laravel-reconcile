<?php

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\ReconcileException;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AddressData;
use IonDonos\Reconcile\Tests\Fixtures\Data\AddressInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\ContactInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\HookInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\NoConstructorInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\OrderInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\PriceInfo;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use Spatie\LaravelData\Attributes\AutoWhenLoadedLazy;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

/**
 * @param  array<string, mixed>  $values
 */
function contact(array $values = []): ContactInfo
{
    return ContactInfo::from(['name' => 'Jan', ...$values]);
}

describe('a value that is not given', function () {
    it('is added when it comes in, and the merge takes it', function () {
        $merge = Reconcile::merge(contact(), contact(['phone_number' => '06 123', 'note' => 'Calls back']));
        expect($merge->changes()->toArray())->toBe([
            ['path' => 'note', 'kind' => 'added', 'old' => null, 'new' => 'Calls back'],
            ['path' => 'phone', 'kind' => 'added', 'old' => null, 'new' => '06 123'],
        ])->and($merge->result()->phone)->toBe('06 123')
            ->and($merge->result()->note)->toBe('Calls back');
    });

    it('is a change that you choose when both sides give one', function () {
        $merge = Reconcile::merge(contact(['phone_number' => '06 123']), contact(['phone_number' => '06 999']));
        expect($merge->changes()->toArray())->toBe([['path' => 'phone', 'kind' => 'changed', 'old' => '06 123', 'new' => '06 999']])
            ->and($merge->result()->phone)->toBe('06 123')
            ->and($merge->pick('phone', Choice::Take)->result()->phone)->toBe('06 999');
    });

    it('is no difference when only the new side does not give it', function () {
        $merge = Reconcile::merge(contact(['phone_number' => '06 123', 'note' => 'Calls back']), contact(['name' => 'Piet']));
        expect(paths($merge->changes()))->toBe(['name'])
            ->and($merge->pick('name', Choice::Take)->result())->toEqual(contact(['name' => 'Piet', 'phone_number' => '06 123', 'note' => 'Calls back']));
    });

    it('stays not given when you leave what comes in', function () {
        $merge = Reconcile::merge(contact(), contact(['phone_number' => '06 123', 'note' => 'Calls back']));
        $merged = $merge->pick('phone', Choice::Leave)->pick('note', Choice::Leave)->result();
        expect($merged->phone)->toBeInstanceOf(Optional::class)->and($merged->note)->toBeInstanceOf(Optional::class);
    });

    it('is seen inside another object', function () {
        $contact = fn (array $address) => contact(['address' => ['street' => 'Main 1', ...$address]]);
        $merge = Reconcile::merge($contact([]), $contact(['city' => 'Gouda']));
        expect(kinds($merge->changes()))->toBe(['address.city' => 'added'])
            ->and($merge->result()->address)->toEqual(new AddressInfo('Main 1', 'Gouda'))
            ->and(Reconcile::diff($contact(['city' => 'Gouda']), $contact([]))->isEmpty())->toBeTrue();
    });
});

it('compares by the rules on a property', function () {
    expect(Reconcile::diff(contact(['email' => 'Jan@X.nl']), contact(['email' => 'jan@x.nl']))->isEmpty())->toBeTrue();
});

it('compares and builds properties outside the constructor', function () {
    $merge = Reconcile::merge(contact(['age' => 40]), contact(['age' => 41]));
    expect($merge->changes()->toArray())->toBe([['path' => 'age', 'kind' => 'changed', 'old' => 40, 'new' => 41]])
        ->and($merge->result()->age)->toBe(40)
        ->and($merge->pick('age', Choice::Take)->result()->age)->toBe(41);
});

it('works for a class without a constructor', function () {
    $merge = Reconcile::merge(NoConstructorInfo::from(['name' => 'Jan', 'city' => null]), NoConstructorInfo::from(['name' => 'Piet', 'city' => 'Gouda']));
    expect($merge->picks())->toBe(['name' => 'keep', 'city' => 'take'])
        ->and($merge->result())->toEqual(NoConstructorInfo::from(['name' => 'Jan', 'city' => 'Gouda']));
});

it('stops on a property that has no value yet', function () {
    expect(fn () => Reconcile::diff(new NoConstructorInfo, new NoConstructorInfo))->toThrow(UnreadableValue::class, 'the property name has not been given a value yet');
});

it('works out a computed property again', function () {
    $merge = Reconcile::merge(contact(), contact(['name' => 'Piet']))->pick('name', Choice::Take);
    expect(paths($merge->changes()))->toBe(['name'])->and($merge->result()->label)->toBe('PIET');
});

it('does not compare a property without a stored value', function () {
    $merge = Reconcile::merge(new HookInfo('Jan'), new HookInfo('Piet'))->pick('name', Choice::Take);
    expect(paths($merge->changes()))->toBe(['name'])->and($merge->result()->shout)->toBe('PIET');
})->skip(PHP_VERSION_ID < 80400, 'Needs PHP 8.4.');

it('does not show a hidden property, and keeps its value', function () {
    $merge = Reconcile::merge(contact(['token' => 'mine', 'age' => null]), contact(['token' => 'theirs', 'age' => 3]));
    expect(paths($merge->changes()))->toBe(['age'])->and($merge->result()->token)->toBe('mine');
});

it('leaves a hidden property alone that has no value yet', function () {
    $make = fn (string $name) => new class($name) extends Data
    {
        #[Hidden]
        public string $token;

        public function __construct(public string $name) {}
    };
    $merged = Reconcile::merge($make('Jan'), $make('Piet'))->pick('name', Choice::Take)->result();
    expect($merged->name)->toBe('Piet')->and(isset($merged->token))->toBeFalse();
});

describe('a lazy value', function () {
    $lazy = fn (Lazy|AddressInfo|null $address, ?int $age = null): ContactInfo => tap(
        new ContactInfo('Jan', null, Optional::create(), $address),
        fn (ContactInfo $contact) => [$contact->note = Optional::create(), $contact->age = $age],
    );
    $address = fn (string $city): AddressInfo => new AddressInfo('Main 1', $city);

    it('is compared by what it gives', function (Closure $old, Closure $new) use ($lazy, $address) {
        $diff = Reconcile::diff($lazy($old(fn () => $address('Gouda'))), $lazy($new(fn () => $address('Delft'))));
        expect($diff->toArray())->toBe([['path' => 'address.city', 'kind' => 'changed', 'old' => 'Gouda', 'new' => 'Delft']])
            ->and(Reconcile::diff($lazy($old(fn () => $address('Gouda'))), $lazy($new(fn () => $address('Gouda'))))->isEmpty())->toBeTrue();
    })->with([
        'on both sides' => [fn (Closure $value) => Lazy::create($value), fn (Closure $value) => Lazy::create($value)],
        'on one side' => [fn (Closure $value) => $value(), fn (Closure $value) => Lazy::create($value)],
        'that the output would leave out' => [fn (Closure $value) => Lazy::when(fn () => false, $value), fn (Closure $value) => Lazy::when(fn () => false, $value)],
        'that gives another one' => [fn (Closure $value) => Lazy::create(fn () => Lazy::create($value)), fn (Closure $value) => $value()],
    ]);

    it('stays lazy when the merge does not change it, and when the merge takes it', function () use ($lazy, $address) {
        $kept = Lazy::create(fn () => $address('Gouda'));
        $taken = Lazy::create(fn () => $address('Delft'));
        expect(Reconcile::merge($lazy($kept), $lazy($taken, 41))->result())->address->toBe($kept)->age->toBe(41)
            ->and(Reconcile::merge($lazy(null), $lazy($taken))->result()->address)->toBe($taken);
    });

    it('becomes a plain value when something inside it changes', function () use ($lazy, $address) {
        $merge = Reconcile::merge($lazy(Lazy::create(fn () => $address('Gouda'))), $lazy(Lazy::create(fn () => $address('Delft'))));
        expect($merge->pick('address.city', Choice::Take)->result()->address)->toEqual($address('Delft'));
    });

    it('can give nothing, whatever its type says', function () {
        $holder = fn (Lazy|string $value) => new class($value) extends Data
        {
            public function __construct(public Lazy|string $value) {}
        };
        $nothing = Lazy::create(fn () => null);
        expect(Reconcile::diff($holder($nothing), $holder($nothing))->isEmpty())->toBeTrue();
    });

    it('is refused when it gives something else than its value', function (Closure $value) use ($lazy) {
        expect(fn () => Reconcile::diff($lazy($value()), $lazy(null)))->toThrow(UnreadableValue::class, 'address cannot be read as record');
    })->with([
        'a closure' => [fn () => Lazy::closure(fn () => new AddressInfo('Main 1', 'Gouda'))],
        'an object of another class' => [fn () => Lazy::create(fn () => new AddressData('Main 1', 'Gouda'))],
    ]);
});

describe('a relation that is not loaded', function () {
    it('gives an error that says which value it is', function () {
        $customer = Customer::create(['name' => 'Jan']);
        expect(fn () => Reconcile::diff(LoadedOrdersInfo::from($customer), LoadedOrdersInfo::from($customer)))->toThrow(function (UnreadableValue $e) {
            expect($e->getMessage())->toContain(LoadedOrdersInfo::class, 'the lazy value at orders could not be fetched')
                ->and($e->getPrevious())->not->toBeNull();
        });
    });

    it('is compared once it is loaded', function () {
        $customer = Customer::create(['name' => 'Jan']);
        $customer->orders()->create(['status' => 'open']);
        $before = LoadedOrdersInfo::from($customer->load('orders'));
        $customer->orders()->update(['status' => 'paid']);
        expect(paths(Reconcile::diff($before, LoadedOrdersInfo::from($customer->fresh()->load('orders')))))->toBe(['orders[1].status']);
    });
});

it('fetches a lazy list once', function () {
    $fetched = 0;
    $make = function (int $id) use (&$fetched): LazyListInfo {
        return new LazyListInfo(Lazy::create(function () use ($id, &$fetched): Collection {
            $fetched++;

            return new Collection([orderInfo($id, 'open')]);
        }));
    };
    $merged = Reconcile::merge($make(1), $make(2))->result();
    expect($merged->orders)->toEqual([orderInfo(1, 'open'), orderInfo(2, 'open')])->and($fetched)->toBe(2);
});

it('compares a promoted property that is not public', function () {
    $merge = Reconcile::merge(new PrivateInfo('Jan', 'a'), new PrivateInfo('Jan', 'b'));
    expect(paths($merge->changes()))->toBe(['code'])
        ->and($merge->pick('code', Choice::Take)->result())->toEqual(new PrivateInfo('Jan', 'b'));
});

it('refuses a Data object in an array that is compared as a whole', function (Closure $value) {
    $make = fn (string $city): MixedInfo => new MixedInfo($value(new AddressInfo('Main 1', $city)));
    expect(fn () => Reconcile::diff($make('Gouda'), $make('Delft')))->toThrow(CannotDescribe::class, 'cannot describe more, it holds '.AddressInfo::class);
})->with([
    'in it' => [fn (AddressInfo $address) => ['home' => $address]],
    'deeper in it' => [fn (AddressInfo $address) => ['home' => [1, ['at' => $address]]]],
    'in a Collection in it' => [fn (AddressInfo $address) => ['home' => new Collection([$address])]],
    'in an object in it' => [fn (AddressInfo $address) => ['home' => (object) ['at' => $address]]],
    'in an ArrayObject in it' => [fn (AddressInfo $address) => ['home' => new ArrayObject([$address])]],
    'in a DataCollection in it' => [fn (AddressInfo $address) => ['home' => new DataCollection(AddressInfo::class, [$address])]],
]);

it('does not cast a value for a second time', function () {
    $merge = Reconcile::merge(PriceInfo::from(['cents' => 12, 'currency' => null]), PriceInfo::from(['cents' => 15, 'currency' => 'EUR']));
    expect($merge->changes()->find('cents')->old)->toBe(1200)
        ->and($merge->result())->cents->toBe(1200)->currency->toBe('EUR')
        ->and($merge->pick('cents', Choice::Take)->result()->cents)->toBe(1500);
});

it('leaves the settings for the output behind', function () {
    $kept = contact()->additional(['page' => 1]);
    expect(Reconcile::merge($kept, contact(['age' => 1]))->result()->getAdditionalData())->toBe([]);
});

it('compares what a model has with what a request sends', function () {
    $customer = Customer::create(['name' => 'Jan', 'email' => 'jan@x.nl', 'phone' => '06 123']);
    $request = Request::create('/', 'POST', ['name' => 'Jan', 'email' => 'piet@x.nl']);
    expect(Reconcile::diff(CustomerInfo::from($customer), CustomerInfo::from($request))->toArray())
        ->toBe([['path' => 'email', 'kind' => 'changed', 'old' => 'jan@x.nl', 'new' => 'piet@x.nl']]);
});

describe('Data classes and plain classes', function () {
    it('can hold each other', function (Closure $make) {
        $merge = Reconcile::merge($make(Optional::create()), $make('Gouda'));
        $path = $merge->changes()->all()[0]->path();
        expect(kinds($merge->changes()))->toBe([$path => 'added'])
            ->and($merge->result())->toEqual($make('Gouda'));
    })->with([
        'a Data object in a plain one' => [fn (string|Optional $city) => new PlainHolder(new AddressInfo('Main 1', $city), [])],
        'a list of Data objects in a plain one' => [fn (string|Optional $city) => new PlainHolder(new AddressInfo('Main 1', null), [new OrderInfo(1, 'open', $city)])],
        'a plain object in a Data one, with a Data object in it' => [fn (string|Optional $city) => new DataHolder(new PlainHolder(new AddressInfo('Main 1', $city), []))],
    ]);
});

it('refuses what it cannot compare or give back, with the reason', function (object $object, string $property, string $reason) {
    expect(fn () => Reconcile::shape($object::class))->toThrow(function (ReconcileException $e) use ($property, $reason) {
        expect($e)->toBeInstanceOf(CannotDescribe::class)->and($e->getMessage())->toContain("cannot describe {$property}, ", $reason);
    });
})->with([
    'more than one type' => [new class('a') extends Data
    {
        public function __construct(public string|int|Optional $value) {}
    }, 'value', 'one type'],
    'mixed' => [new class('a') extends Data
    {
        public function __construct(public mixed $value) {}
    }, 'value', 'one type'],
    'a type that is made of two' => [new class(null) extends Data
    {
        public function __construct(public (Countable&Traversable)|string|null $value) {}
    }, 'value', 'one type'],
    'a readonly property outside the constructor' => [new class extends Data
    {
        public readonly string $value;
    }, 'value', 'readonly'],
    'a constructor that asks for more' => [new class('a', 'b') extends Data
    {
        public function __construct(public string $value, string $other) {}
    }, 'other', 'not a property'],
    'an optional key' => [new class(1) extends Data
    {
        public function __construct(#[Key] public int|Optional $id) {}
    }, 'id', '#[Key]'],
    'a lazy key' => [new class(1) extends Data
    {
        public function __construct(#[Key] public int|Lazy $id) {}
    }, 'id', '#[Key]'],
    'a hidden key' => [new class(1) extends Data
    {
        public function __construct(#[Key, Hidden] public int $id) {}
    }, 'id', '#[Key]'],
    'a computed key' => [new class(1) extends Data
    {
        #[Computed, Key]
        public int $id;

        public function __construct(public int $value)
        {
            $this->id = $value;
        }
    }, 'id', '#[Key]'],
]);

it('refuses a Data class with nothing to compare', function () {
    $object = new class('a') extends Data
    {
        public function __construct(#[Hidden] public string $token) {}
    };
    expect(fn () => Reconcile::shape($object::class))->toThrow(CannotDescribe::class, 'it has no public property to compare');
});

it('builds a class whose constructor sets a property of the same name', function () {
    $make = fn (string $name, ?string $city) => new class($name, $city) extends Data
    {
        public readonly string $name;

        public ?string $city;

        public function __construct(string $name, ?string $city)
        {
            $this->name = $name;
            $this->city = $city;
        }
    };
    expect(Reconcile::merge($make('Jan', null), $make('Piet', 'Gouda'))->result())->toEqual($make('Jan', 'Gouda'));
});

final class LoadedOrdersInfo extends Data
{
    public function __construct(#[AutoWhenLoadedLazy, DataCollectionOf(OrderStatusInfo::class)] public Lazy|array $orders) {}
}

final class OrderStatusInfo extends Data
{
    public function __construct(#[Key] public int $id, public string $status) {}
}

final class LazyListInfo extends Data
{
    public function __construct(#[DataCollectionOf(OrderInfo::class)] public Lazy|array $orders) {}
}

final class PrivateInfo extends Data
{
    public function __construct(public string $name, private string $code) {}
}

final class MixedInfo extends Data
{
    public function __construct(/** @var array<string, mixed> */ public array $more) {}
}

final class CustomerInfo extends Data
{
    public function __construct(public string $name, public string|Optional|null $email, public string|Optional|null $phone) {}
}

final class PlainHolder
{
    /** @param  list<OrderInfo>  $orders */
    public function __construct(public AddressInfo $address, public array $orders) {}
}

final class DataHolder extends Data
{
    public function __construct(public PlainHolder $holder) {}
}
