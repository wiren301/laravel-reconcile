<?php

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\ClassMismatch;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AddressData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\BasketData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\InvoiceData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\LooseNamedData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\MoneyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NamedData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NetPriceData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PriceData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\SalePriceData;
use IonDonos\Reconcile\Tests\Fixtures\FakeDescriber;

it('finds no change for case and spaces in an email', function () {
    expect(Reconcile::diff(customerData(email: ' Jan@X.nl'), customerData(email: 'jan@x.nl'))->isEmpty())->toBeTrue();
});

it('merges by filling blanks and keeps stored values as they are', function () {
    $keep = customerData(email: null, orders: [new OrderData(1, 'open')]);
    $other = customerData(email: ' A@x.nl ', orders: [new OrderData(1, 'paid'), $added = new OrderData(2, 'open')]);
    $merged = Reconcile::merge($keep, $other)->result();
    expect($merged->email)->toBe(' A@x.nl ')
        ->and($merged->orders[0]->status)->toBe('open')
        ->and($merged->orders[1])->toBe($added)
        ->and($keep->email)->toBeNull();
});

it('applies a pick inside a paired item', function () {
    $merged = Reconcile::merge(customerData(orders: [new OrderData(1, 'open')]), customerData(orders: [new OrderData(1, 'paid')]))
        ->pick('orders[1].status', Choice::Take)->result();
    expect($merged->orders[0]->status)->toBe('paid');
});

it('lets a configured describer go first', function () {
    config(['reconcile.describers' => [FakeDescriber::class]]);
    expect(Reconcile::shape(CustomerData::class)->name)->toBe('fake');
});

it('keeps the same instance for what has no taken change', function () {
    $address = new AddressData('Main 1', 'Utrecht');
    $order = new OrderData(1, 'open');
    $keep = customerData(address: $address, orders: [$order]);
    $merged = Reconcile::merge($keep, customerData(name: 'Other', address: $address, orders: [$order]))->result();
    expect($merged->address)->toBe($address)->and($merged->orders[0])->toBe($order)->and($merged->name)->toBe($keep->name);
});

it('takes a whole nested record, and rebuilds one with a taken inner change', function () {
    $other = new AddressData('Side 2', 'Delft');
    $whole = Reconcile::merge(customerData(address: null), customerData(address: $other))->result();
    expect($whole->address)->toBe($other);

    $inner = Reconcile::merge(customerData(address: new AddressData('Main 1', null)), customerData(address: new AddressData('Main 1', 'Delft')))->result();
    expect($inner->address->city)->toBe('Delft')->and($inner->address->line)->toBe('Main 1');
});

it('orders lists as kept items first, then taken added items, and adds value-list values', function () {
    $merged = Reconcile::merge(
        customerData(orders: [new OrderData(2, 'a')], tags: ['x']),
        customerData(orders: [new OrderData(1, 'b'), new OrderData(2, 'a')], tags: ['y', 'x']),
    )->result();
    expect(array_map(fn ($o) => $o->id, $merged->orders))->toBe([2, 1])->and($merged->tags)->toBe(['x', 'y']);
});

it('can leave an added item out and reports taken and left', function () {
    $merge = Reconcile::merge(customerData(orders: []), customerData(orders: [new OrderData(1, 'b')]))->pick('orders[1]', Choice::Leave);
    expect($merge->result()->orders)->toBe([])->and(paths($merge->left()))->toBe(['orders[1]'])->and($merge->taken()->isEmpty())->toBeTrue();
});

it('compares lists with text keys, but does not build a new one that would lose them', function (array $keep, array $other) {
    $merge = Reconcile::merge(customerData(orders: $keep), customerData(orders: $other));
    expect(kinds($merge->changes()))->toBe(['orders[2]' => 'added'])
        ->and(fn () => $merge->result())->toThrow(CannotDescribe::class, 'orders')
        ->and($merge->pick('orders[2]', Choice::Leave)->result()->orders)->toBe($keep);
})->with([
    'in the kept one' => [fn () => ['first' => new OrderData(1, 'open')], fn () => [new OrderData(1, 'open'), new OrderData(2, 'open')]],
    'in the other one' => [fn () => [new OrderData(1, 'open')], fn () => ['first' => new OrderData(1, 'open'), 'second' => new OrderData(2, 'open')]],
]);

it('does not build a new list of values that would lose text keys', function () {
    $merge = Reconcile::merge(customerData(tags: ['first' => 'x']), customerData(tags: ['y', 'x']));
    expect(fn () => $merge->result())->toThrow(CannotDescribe::class, 'tags');
});

it('refuses different classes and unknown classes', function () {
    expect(fn () => Reconcile::diff(customerData(), new AddressData('a', null)))->toThrow(ClassMismatch::class);
    expect(fn () => Reconcile::shape(Model::class))->toThrow(CannotDescribe::class);
});

it('stops on two objects it cannot see into, instead of calling them the same', function (Closure $run) {
    expect(fn () => $run((object) ['name' => 'a'], (object) ['name' => 'b']))->toThrow(CannotDescribe::class, 'stdClass');
})->with(['diff' => [fn (object $a, object $b) => Reconcile::diff($a, $b)], 'merge' => [fn (object $a, object $b) => Reconcile::merge($a, $b)]]);

it('compares, and rebuilds, an object whose promoted properties are not public', function (Closure $make) {
    $merge = Reconcile::merge($make(1, 'EUR'), $make(2, 'EUR'));
    expect($merge->changes()->toArray())->toBe([['path' => 'amount', 'kind' => 'changed', 'old' => 1, 'new' => 2]])
        ->and($merge->pick('amount', Choice::Take)->result())->toEqual($make(2, 'EUR'))
        ->and(Reconcile::diff($make(1, 'EUR'), $make(1, 'EUR'))->isEmpty())->toBeTrue();
})->with([
    'private' => [fn (int $amount, string $currency) => new class($amount, $currency)
    {
        public function __construct(private int $amount, private string $currency) {}
    }],
    'protected' => [fn (int $amount, string $currency) => new class($amount, $currency)
    {
        public function __construct(protected int $amount, protected string $currency) {}
    }],
]);

it('compares, and rebuilds, an object with private properties inside another one', function () {
    $invoice = fn (int $amount) => new InvoiceData(7, new MoneyData($amount, 'EUR'));
    $merge = Reconcile::merge($invoice(1), $invoice(2));
    expect($merge->changes()->toArray())->toBe([['path' => 'total.amount', 'kind' => 'changed', 'old' => 1, 'new' => 2]])
        ->and($merge->pick('total.amount', Choice::Take)->result())->toEqual($invoice(2));
});

it('compares, and rebuilds, an object whose private properties are of the class it extends', function () {
    $merge = Reconcile::merge(new SalePriceData(1, 'EUR'), new SalePriceData(2, 'USD'));
    expect($merge->changes()->toArray())->toBe([
        ['path' => 'amount', 'kind' => 'changed', 'old' => 1, 'new' => 2],
        ['path' => 'currency', 'kind' => 'changed', 'old' => 'EUR', 'new' => 'USD'],
    ])->and($merge->pick('amount', Choice::Take)->result())->toEqual(new SalePriceData(2, 'EUR'));
});

it('compares an object inside another one by the class it is declared as', function (PriceData $old, PriceData $new) {
    expect(Reconcile::diff(new BasketData($old), new BasketData($new))->toArray())
        ->toBe([['path' => 'price.amount', 'kind' => 'changed', 'old' => 1, 'new' => 2]]);
})->with([
    'with the same constructor' => [new SalePriceData(1, 'EUR'), new SalePriceData(2, 'EUR')],
    'with a constructor of its own' => [new NetPriceData(1), new NetPriceData(2)],
]);

it('goes by the rules that a class gives to a property of the one it extends', function () {
    expect(Reconcile::diff(new LooseNamedData('Book'), new LooseNamedData('BOOK'))->isEmpty())->toBeTrue()
        ->and(Reconcile::diff(new NamedData('Book'), new NamedData('BOOK'))->isEmpty())->toBeFalse();
});
