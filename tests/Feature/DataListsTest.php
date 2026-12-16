<?php

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Data\HasOrders;
use IonDonos\Reconcile\Tests\Fixtures\Data\OrderInfo;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\PaginatedDataCollection;

/**
 * @return list<string>
 */
function orderInfos(mixed $list): array
{
    $items = $list instanceof DataCollection ? $list->items() : collect($list)->all();

    return array_map(fn (OrderInfo $order): string => $order->id.' '.$order->status, $items);
}

it('pairs the items of a list by their key, however the list is declared', function (string $name, Closure $make) {
    $kept = orderInfo(1, 'open');
    $added = orderInfo(3, 'new');
    $merge = Reconcile::merge(
        lists([$name => $make([$kept, orderInfo(2, 'open')])]),
        lists([$name => $make([orderInfo(2, 'paid'), $added])]),
    );
    $merged = $merge->pick("{$name}[2].status", Choice::Take)->result()->{$name};

    expect(kinds($merge->changes()))->toBe(["{$name}[1]" => 'removed', "{$name}[2].status" => 'changed', "{$name}[3]" => 'added'])
        ->and(orderInfos($merged))->toBe(['1 open', '2 paid', '3 new'])
        ->and(get_debug_type($merged))->toBe(get_debug_type($make([])))
        ->and($merged[0])->toBe($kept)
        ->and($merged[2])->toBe($added);
})->with([
    'brackets' => ['brackets', fn (array $orders) => $orders],
    'optional' => ['optional', fn (array $orders) => $orders],
    'a Collection that can be lazy' => ['lazy', fn (array $orders) => new Collection($orders)],
    '@property on the class' => ['onClass', fn (array $orders) => $orders],
    'a documented DataCollection' => ['documented', fn (array $orders) => new DataCollection(OrderInfo::class, $orders)],
    'a DataCollection with an attribute' => ['collection', fn (array $orders) => new DataCollection(OrderInfo::class, $orders)],
    'an array with an attribute' => ['attribute', fn (array $orders) => $orders],
    'a Collection with an attribute' => ['laravel', fn (array $orders) => new Collection($orders)],
    '@param on the constructor' => ['onConstructor', fn (array $orders) => $orders],
]);

it('builds the kind of list that the property is declared as', function (string $name, Closure $given, string $kind) {
    $lazy = fn (int $id) => lists([$name => Lazy::create(fn () => $given([orderInfo($id, 'open')]))]);
    $merged = Reconcile::merge($lazy(1), $lazy(2))->result()->{$name};
    expect(get_debug_type($merged))->toBe($kind)->and(orderInfos($merged))->toBe(['1 open', '2 open']);
})->with([
    'a Collection for an array' => ['lazyArray', fn (array $orders) => new Collection($orders), 'array'],
    'an array for a Collection' => ['lazy', fn (array $orders) => $orders, Collection::class],
    'a DataCollection for an array' => ['lazyArray', fn (array $orders) => new DataCollection(OrderInfo::class, $orders), 'array'],
    'a Collection for one of another class' => ['lazyEloquent', fn (array $orders) => new Collection($orders), EloquentCollection::class],
    'a Collection of a class that fits' => ['lazy', fn (array $orders) => new EloquentCollection($orders), EloquentCollection::class],
    'a Collection for a DataCollection' => ['lazyData', fn (array $orders) => new Collection($orders), DataCollection::class],
]);

it('reads what a list holds from the place where it is written', function () {
    expect(Reconcile::shape(DocumentedChildInfo::class)->field('orders')->shape->name)->toBe(OrderInfo::class)
        ->and(Reconcile::shape(GrandchildInfo::class)->field('orders')->shape->name)->toBe(OrderInfo::class)
        ->and(Reconcile::shape(TraitInfo::class)->field('orders')->shape->name)->toBe(OrderInfo::class);
});

it('builds a plain list from a lazy one that gets another item', function () {
    $lazy = fn (OrderInfo ...$orders) => Lazy::create(fn () => new Collection($orders));
    $merged = Reconcile::merge(lists(['lazy' => $lazy(orderInfo(1, 'open'))]), lists(['lazy' => $lazy(orderInfo(2, 'open'))]))->result();
    expect($merged->lazy)->toBeInstanceOf(Collection::class)->and(orderInfos($merged->lazy))->toBe(['1 open', '2 open']);
});

describe('a list that is not given', function () {
    it('gets the items that come in, in the kind of list they come in', function (string $name, Closure $make) {
        $merge = Reconcile::merge(lists([$name => Optional::create()]), lists([$name => $make([orderInfo(1, 'open'), orderInfo(2, 'open')])]));
        expect(kinds($merge->changes()))->toBe(["{$name}[1]" => 'added', "{$name}[2]" => 'added']);

        $merged = $merge->pick("{$name}[1]", Choice::Leave)->result()->{$name};
        expect(orderInfos($merged))->toBe(['2 open'])->and(get_debug_type($merged))->toBe(get_debug_type($make([])));
    })->with([['optional', fn (array $orders) => $orders]]);

    it('stays not given when nothing in it is taken', function () {
        $merge = Reconcile::merge(lists(['optional' => Optional::create()]), lists(['optional' => [orderInfo(1, 'open')]]));
        expect($merge->pick('optional[1]', Choice::Leave)->result()->optional)->toBeInstanceOf(Optional::class);
    });

    it('says nothing about the items the other side has', function () {
        expect(Reconcile::diff(lists(['optional' => [orderInfo(1, 'open')]]), lists(['optional' => Optional::create()]))->isEmpty())->toBeTrue();
    });

    it('can be a DataCollection', function () {
        $holder = fn (DataCollection|Optional $orders) => new class($orders) extends Data
        {
            public function __construct(#[DataCollectionOf(OrderInfo::class)] public DataCollection|Optional $orders) {}
        };
        $merged = Reconcile::merge($holder(Optional::create()), $holder(new DataCollection(OrderInfo::class, [orderInfo(1, 'open')])))->result();
        expect($merged->orders)->toBeInstanceOf(DataCollection::class)->and(orderInfos($merged->orders))->toBe(['1 open']);
    });
});

it('compares a list of plain values as a set', function () {
    $merge = Reconcile::merge(lists(['tags' => ['vip']]), lists(['tags' => ['news', 'vip']]));
    expect(kinds($merge->changes()))->toBe(['tags[news]' => 'added'])->and($merge->result()->tags)->toBe(['vip', 'news']);
});

it('fills in a list of plain values that was not given', function () {
    $merge = Reconcile::merge(lists(['optionalTags' => Optional::create()]), lists(['optionalTags' => ['news', 'vip']]));
    expect(kinds($merge->changes()))->toBe(['optionalTags[news]' => 'added', 'optionalTags[vip]' => 'added'])
        ->and($merge->result()->optionalTags)->toBe(['news', 'vip']);
});

it('finds a value that comes in on an item both sides have', function () {
    $merge = Reconcile::merge(lists(['brackets' => [orderInfo(1, 'open')]]), lists(['brackets' => [new OrderInfo(1, 'open', 'Call first')]]));
    expect($merge->changes()->toArray())->toBe([['path' => 'brackets[1].note', 'kind' => 'added', 'old' => null, 'new' => 'Call first']])
        ->and($merge->result()->brackets[0]->note)->toBe('Call first');
});

it('compares an array without objects in it as a whole', function () {
    $object = new class([]) extends Data
    {
        public function __construct(/** @var array<string, mixed> */ public array $settings) {}
    };
    expect(Reconcile::shape($object::class)->field('settings')->type)->toBe(FieldType::Json);
});

it('refuses a list it cannot compare, with the reason', function (object $object, string $reason) {
    expect(fn () => Reconcile::shape($object::class))->toThrow(CannotDescribe::class, $reason);
})->with([
    'without a word on what is in it' => [fn () => new class([]) extends Data
    {
        public function __construct(public array $orders) {}
    }, 'needs a doc comment'],
    'a DataCollection without a word on what is in it' => [fn () => new class(new DataCollection(OrderInfo::class, [])) extends Data
    {
        public function __construct(public DataCollection $orders) {}
    }, 'needs a doc comment'],
    'items without a key' => [fn () => new class([]) extends Data
    {
        public function __construct(#[DataCollectionOf(KeylessInfo::class)] public array $orders) {}
    }, '#[Key]'],
    'pages of a DataCollection' => [fn () => new class(new PaginatedDataCollection(OrderInfo::class, new LengthAwarePaginator([], 0, 10))) extends Data
    {
        public function __construct(#[DataCollectionOf(OrderInfo::class)] public PaginatedDataCollection $orders) {}
    }, 'page'],
    'pages of a list' => [fn () => new class(new LengthAwarePaginator([], 0, 10)) extends Data
    {
        public function __construct(#[DataCollectionOf(OrderInfo::class)] public LengthAwarePaginator $orders) {}
    }, 'page'],
    'pages with a cursor' => [fn () => new class(new CursorPaginator([], 10)) extends Data
    {
        public function __construct(#[DataCollectionOf(OrderInfo::class)] public CursorPaginator $orders) {}
    }, 'page'],
    'Data objects in a Collection with text keys' => [fn () => new TextKeysCollectionInfo(new Collection), 'not as a list like OrderInfo[]'],
    'a list with Data objects and nothing, written with a question mark' => [fn () => new NullableItemsInfo([]), 'not as a list like OrderInfo[]'],
    'Data objects under text keys' => [fn () => new TextKeysInfo([]), 'not as a list like OrderInfo[]'],
    'Data objects deeper in an array' => [fn () => new DeeperInfo([]), 'not as a list like OrderInfo[]'],
    'a list with Data objects and nothing' => [fn () => new GapsInfo([]), 'not as a list like OrderInfo[]'],
    'Data objects under text keys in a plain class' => [fn () => new class([])
    {
        public function __construct(/** @var array<string, OrderInfo> */ public array $orders) {}
    }, 'not as a list like OrderInfo[]'],
]);

final class KeylessInfo extends Data
{
    public function __construct(public int $id) {}
}

final class TextKeysInfo extends Data
{
    public function __construct(/** @var array<string, OrderInfo> */ public array $orders) {}
}

final class DeeperInfo extends Data
{
    public function __construct(/** @var array<string, list<OrderInfo>> */ public array $orders) {}
}

final class GapsInfo extends Data
{
    public function __construct(/** @var list<OrderInfo|null> */ public array $orders) {}
}

final class TextKeysCollectionInfo extends Data
{
    public function __construct(/** @var Collection<string, OrderInfo> */ public Collection $orders) {}
}

final class NullableItemsInfo extends Data
{
    public function __construct(/** @var list<?OrderInfo> */ public array $orders) {}
}

class UndocumentedInfo extends Data
{
    public array $orders = [];
}

/**
 * @property OrderInfo[] $orders
 */
final class DocumentedChildInfo extends UndocumentedInfo {}

final class TraitInfo extends Data
{
    use HasOrders;
}

/**
 * @property OrderInfo[] $orders
 */
class DocumentedParentInfo extends Data
{
    public array $orders = [];
}

final class GrandchildInfo extends DocumentedParentInfo {}
