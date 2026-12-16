<?php

use Illuminate\Support\Collection;
use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Data\ListsInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\OrderInfo;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

describe('an array of texts that says nothing about its keys', function () {
    $make = fn (?array $values) => new class($values)
    {
        public function __construct(/** @var string[]|null */ public ?array $values) {}
    };

    it('is compared as a whole, with its keys and its order', function (?array $old, ?array $new, bool $isSame) use ($make) {
        expect(paths(Reconcile::diff($make($old), $make($new))))->toBe($isSame ? [] : ['values']);
    })->with([
        'the same' => [['nl' => 'Taxi', 'en' => 'Taxi'], ['en' => 'Taxi', 'nl' => 'Taxi'], true],
        'values that changed places' => [['nl' => 'Ja', 'en' => 'Yes'], ['nl' => 'Yes', 'en' => 'Ja'], false],
        'another order' => [['a', 'b'], ['b', 'a'], false],
        'a value that is in it twice' => [['a', 'a'], ['a'], false],
        'nothing' => [null, ['a'], false],
    ]);
});

describe('a list with text keys', function () {
    it('is refused, because a difference in the keys would not show', function (Closure $make) {
        expect(fn () => Reconcile::diff($make(), $make()))->toThrow(UnreadableValue::class, 'has text keys');
    })->with([
        'of objects' => [fn (): CustomerData => customerData(orders: ['first' => new OrderData(1, 'open')])],
        'of texts' => [fn (): CustomerData => customerData(tags: ['nl' => 'Ja'])],
        'of Data objects' => [fn (): ListsInfo => lists(['brackets' => ['first' => orderInfo(1, 'open')]])],
        'in a DataCollection' => [fn (): ListsInfo => lists(['collection' => new DataCollection(OrderInfo::class, ['first' => orderInfo(1, 'open')])])],
    ]);
});

describe('the numbers of the items in a list', function () {
    it('stay as they are in a merge', function (string $name, Closure $list, array $kept, array $other, array $expected) {
        $make = fn (array $ids): ListsInfo => lists([$name => $list(array_map(fn (int $id): OrderInfo => orderInfo($id, 'open'), $ids))]);
        $merged = Reconcile::merge($make($kept), $make($other))->result()->{$name};
        expect(collect($merged)->map(fn (OrderInfo $order): int => $order->id)->all())->toBe($expected);
    })->with([
        'in an array' => ['brackets', fn (array $items) => $items],
        'in a Collection' => ['laravel', fn (array $items) => new Collection($items)],
    ])->with([
        'two plain lists' => [[1], [2, 1, 3], [1, 2, 3]],
        'numbered by id' => [[10 => 10], [10 => 10, 20 => 20], [10 => 10, 20 => 20]],
        'nothing yet' => [[], [10 => 10], [10 => 10]],
        'a number that is taken' => [[1 => 5], [1 => 6], [1 => 5, 2 => 6]],
    ]);

    it('stay as they are when something in an item changes', function () {
        $orders = fn (string $status) => customerData(orders: [10 => new OrderData(10, 'open'), 20 => new OrderData(20, $status)]);
        $merged = Reconcile::merge($orders('open'), $orders('paid'))->pick('orders[20].status', Choice::Take)->result();
        expect($merged->orders)->toEqual([10 => new OrderData(10, 'open'), 20 => new OrderData(20, 'paid')]);
    });

    it('stay as they are in a list of values', function () {
        $make = fn (array $tags) => new class($tags)
        {
            public function __construct(/** @var array<int, string> */ public array $tags) {}
        };
        expect(Reconcile::merge($make([10 => 'a']), $make([10 => 'a', 20 => 'b']))->result()->tags)->toBe([10 => 'a', 20 => 'b']);
    });
});

it('reads a list that is written in two ways', function () {
    $object = new class(new Collection)
    {
        public function __construct(/** @var Collection<int, OrderData>|OrderData[] */ public Collection $orders) {}
    };
    expect(Reconcile::shape($object::class)->field('orders')->shape->name)->toBe(OrderData::class);
});

it('compares a list as a whole when it is written as two different ones', function () {
    $object = new class([])
    {
        public function __construct(/** @var list<OrderData>|list<CustomerData> */ public array $records) {}
    };
    expect(Reconcile::shape($object::class)->field('records')->type)->toBe(FieldType::Json);
});

it('refuses a new list that does not get the items it is built with', function () {
    $list = fn (string $class, ParentItem ...$items) => new DataCollection($class, $items);
    $merge = Reconcile::merge(new ItemsHolder($list(ChildItem::class, new ChildItem(1))), new ItemsHolder($list(ParentItem::class, new ParentItem(2))));
    expect(fn () => $merge->result())->toThrow(CannotDescribe::class, 'cannot describe items, a new list does not get the items it is built with');
});

class ParentItem extends Data
{
    public function __construct(#[Key] public int $id) {}
}

final class ChildItem extends ParentItem {}

final class ItemsHolder extends Data
{
    /** @param  DataCollection<int, ParentItem>  $items */
    public function __construct(public DataCollection $items) {}
}
