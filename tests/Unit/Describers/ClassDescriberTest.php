<?php

use App\number;
use Illuminate\Support\Collection;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeKind;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\FillBlanks;
use IonDonos\Reconcile\Core\ItemKey;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\ClassDescriber;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Tests\Fixtures\Classes;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AbstractData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AliasedListData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\BareArrayData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CollectionData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\ContractData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\DocumentedTypesData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\ExtraPropertyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\FloatKeyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\KeylessListData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\MixedData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NoConstructorData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NullableKeyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NullableListData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\ParamDocData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PostalData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PureEnumData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\SelfReferencingData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Suit;
use IonDonos\Reconcile\Tests\Fixtures\Classes\UnionData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\UnpromotedData;

it('describes a class by its property types and doc comments', function () {
    $shape = (new ClassDescriber)->shape(CustomerData::class);
    expect(array_map(fn ($f) => [$f->name, $f->type->value, $f->nullable], $shape->fields))->toBe([
        ['name', 'text', false], ['email', 'text', true], ['age', 'integer', true], ['address', 'record', true],
        ['orders', 'record_list', false], ['tags', 'value_list', false], ['status', 'enum', true],
        ['bornOn', 'datetime', true], ['settings', 'json', false],
    ])->and($shape->field('orders')->shape->key)->toBe(['id'])
        ->and($shape->field('email')->rules[0])->toBeInstanceOf(IgnoreCase::class);
});

it('resolves short and aliased names, reads @param and Collections', function (string $class) {
    expect((new ClassDescriber)->shape($class)->field('orders')->shape->name)->toBe(OrderData::class);
})->with([AliasedListData::class, ParamDocData::class, CollectionData::class]);

it('collects a composite key in declaration order', function () {
    expect((new ClassDescriber)->shape(PostalData::class)->key)->toBe(['country', 'zip']);
});

it('refuses a class it cannot describe, naming class and property', function (string $class, string $mention) {
    expect(fn () => (new ClassDescriber)->shape($class))
        ->toThrow(CannotDescribe::class, $class)
        ->and(fn () => (new ClassDescriber)->shape($class))->toThrow(CannotDescribe::class, $mention);
})->with([
    [MixedData::class, 'value'], [UnionData::class, 'value'], [BareArrayData::class, 'items'],
    [KeylessListData::class, 'items'], [NullableListData::class, 'items'], [PureEnumData::class, 'suit'],
    [SelfReferencingData::class, 'parent'], [UnpromotedData::class, 'value'], [NullableKeyData::class, 'id'],
    [FloatKeyData::class, 'id'], [ExtraPropertyData::class, 'extra'], [NoConstructorData::class, 'name'],
    [AbstractData::class, 'abstract'], [ContractData::class, 'no describer'], [Suit::class, 'enum'],
]);

it('refuses a class with nothing to describe, and says what a class needs', function (object $object) {
    expect(fn () => (new ClassDescriber)->shape($object::class))->toThrow(function (CannotDescribe $e) use ($object) {
        expect($e->getMessage())->toContain($object::class, 'it has no promoted constructor property', 'describer');
    });
})->with([
    'stdClass' => [(object) ['name' => 'a']],
    'a closure' => [fn (): Closure => fn () => null],
    'no state at all' => [new class {}],
    'only private state' => [new class('a')
    {
        private string $name;

        public function __construct(string ...$names)
        {
            $this->name = $names[0];
        }
    }],
    'only static properties' => [new class
    {
        public static string $name = 'a';
    }],
]);

it('asks for a describer of the class that is compared, also when what it holds has nothing to describe', function (object $holder) {
    expect(fn () => (new ClassDescriber)->shape($holder::class))->toThrow(function (CannotDescribe $e) use ($holder) {
        expect($e->getMessage())->toStartWith('stdClass: ')->toEndWith('or register a describer for '.$holder::class.'.');
    });
})->with([
    'in a property' => [new class(new stdClass)
    {
        public function __construct(public stdClass $value) {}
    }],
    'in a list' => [new class([])
    {
        public function __construct(/** @var list<stdClass> */ public array $items) {}
    }],
]);

describe('a name in the doc comment of a list', function () {
    it('has to be a class that exists', function (object $object, string $name) {
        expect(fn () => (new ClassDescriber)->shape($object::class))->toThrow(function (CannotDescribe $e) use ($object, $name) {
            expect($e->getMessage())->toContain($object::class, 'cannot describe items', " {$name},", 'use statement');
        });
    })->with([
        'misspelled' => [new class([])
        {
            public function __construct(/** @var list<OrderDate> */ public array $items) {}
        }, 'OrderDate'],
        'not imported' => [new class([])
        {
            public function __construct(/** @var list<Profile> */ public array $items) {}
        }, 'Profile'],
        'with its namespace, in @param' => [new class([])
        {
            /** @param  list<App\Models\Missing>  $items */
            public function __construct(public array $items) {}
        }, 'App\Models\Missing'],
        'relative to an imported namespace' => [new class([])
        {
            public function __construct(/** @var array<int, Classes\Missing> */ public array $items) {}
        }, 'IonDonos\Reconcile\Tests\Fixtures\Classes\Missing'],
        'in a Collection' => [new class(new Collection)
        {
            public function __construct(/** @var Collection<int, Missing> */ public Collection $items) {}
        }, 'Missing'],
        'in a list that can be null' => [new class(null)
        {
            public function __construct(/** @var list<Missing>|null */ public ?array $items) {}
        }, 'Missing'],
        'in another namespace, called like a type' => [new class([])
        {
            public function __construct(/** @var list<number> */ public array $items) {}
        }, 'App\number'],
        'called like a template of something else' => [new class([])
        {
            public function __construct(/** @var list<TItem> */ public array $items) {}

            /**
             * @template TItem
             *
             * @param  TItem  $item
             * @return TItem
             */
            public function same(mixed $item): mixed
            {
                return $item;
            }
        }, 'TItem'],
    ]);

    it('can be a type that PHP has no class for', function (string $property) {
        expect((new ClassDescriber)->shape(DocumentedTypesData::class)->field($property)->type)->toBe(FieldType::Json);
    })->with(fn (): array => array_values(array_diff(array_map(
        fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(DocumentedTypesData::class))->getProperties(),
    ), ['texts', 'filled', 'classes', 'numbers', 'range', 'brackets'])));

    it('can be written with brackets, or without the type of the key, when it holds objects', function (object $object) {
        $shape = (new ClassDescriber)->shape($object::class);
        expect($shape->field('orders')->type)->toBe(FieldType::RecordList)
            ->and($shape->field('orders')->shape->name)->toBe(OrderData::class)
            ->and($shape->field('tags')->type)->toBe(FieldType::Json);
    })->with([
        'brackets' => [new class([], [])
        {
            public function __construct(
                /** @var OrderData[] */
                public array $orders,
                /** @var string[] */
                public array $tags,
            ) {}
        }],
        'only the type of the item' => [new class(new Collection, [])
        {
            public function __construct(
                /** @var Collection<OrderData> */
                public Collection $orders,
                /** @var array<string> */
                public array $tags,
            ) {}
        }],
    ]);

    it('is compared as a whole when its keys can be text', function (object $object) {
        expect((new ClassDescriber)->shape($object::class)->field('orders')->type)->toBe(FieldType::Json);
    })->with([
        [new class([])
        {
            public function __construct(/** @var array<string, OrderData> */ public array $orders) {}
        }],
        [new class([])
        {
            public function __construct(/** @var array<int|string, OrderData> */ public array $orders) {}
        }],
        [new class([])
        {
            public function __construct(/** @var array<array-key, OrderData> */ public array $orders) {}
        }],
    ]);

    it('can be a narrower text or number', function (string $property, FieldType $type) {
        expect((new ClassDescriber)->shape(DocumentedTypesData::class)->field($property)->itemType)->toBe($type);
    })->with([
        ['texts', FieldType::Text], ['filled', FieldType::Text], ['classes', FieldType::Text],
        ['numbers', FieldType::Integer], ['range', FieldType::Integer],
    ]);
});

it('stops on a list of records it cannot rebuild, instead of leaving items out', function (array $keep, array $other, string $mention) {
    $describer = new ClassDescriber;
    $orders = $describer->shape(CustomerData::class)->field('orders');
    $snapshot = fn (array $values): Snapshot => new Snapshot(
        new Shape(CustomerData::class, [$orders]), $values, customerData(orders: [new OrderData(1, 'open')]),
    );
    $order = $describer->snapshot(new OrderData(2, 'open'));
    $added = new Change(['orders', new ItemKey([2])], ChangeKind::Added, null, array_key_exists('added', $other) ? $other['added'] : $order, $orders);
    unset($other['added']);
    $plan = MergePlan::make($snapshot($keep), $snapshot($other), new ChangeSet([$added]), new FillBlanks, new Sameness);
    expect(fn () => $describer->rebuild($plan))->toThrow(function (UnreadableValue $e) use ($mention) {
        expect($e->getMessage())->toContain(CustomerData::class, 'at orders ', $mention);
    });
})->with([
    'the kept list is no array' => [['orders' => collect()], ['orders' => []], 'Collection'],
    'the other list is no array' => [['orders' => []], ['orders' => collect()], 'Collection'],
    'an item is no snapshot' => [['orders' => [['id' => 1]]], ['orders' => []], 'array'],
    'a taken item is no snapshot' => [['orders' => []], ['orders' => [], 'added' => new OrderData(2, 'open')], OrderData::class],
]);

it('stops on a taken item that the other list does not have', function (array $path) {
    $describer = new ClassDescriber;
    $orders = $describer->shape(CustomerData::class)->field('orders');
    $customer = $describer->snapshot(customerData(orders: [new OrderData(1, 'open')]));
    $taken = new Change(['orders', new ItemKey([2]), ...$path], ChangeKind::Added, null, $describer->snapshot(new OrderData(2, 'open')), $orders);
    $plan = MergePlan::make($customer, $customer, new ChangeSet([$taken]), new FillBlanks, new Sameness);
    expect(fn () => $describer->rebuild($plan))->toThrow(CannotDescribe::class, 'cannot describe orders, a taken item is not in the other list');
})->with(['the whole item' => [[]], 'a value in it' => [['status']]]);

it('stops on a list of values it cannot rebuild, instead of dropping the kept ones', function () {
    $describer = new ClassDescriber;
    $tags = $describer->shape(CustomerData::class)->field('tags');
    $snapshot = fn (mixed $list): Snapshot => new Snapshot(new Shape(CustomerData::class, [$tags]), ['tags' => $list], customerData(tags: ['x']));
    $added = new Change(['tags', new ItemKey(['y'])], ChangeKind::Added, null, 'y', $tags);
    $plan = MergePlan::make($snapshot('x'), $snapshot(['y']), new ChangeSet([$added]), new FillBlanks, new Sameness);
    expect(fn () => $describer->rebuild($plan))->toThrow(UnreadableValue::class, 'at tags cannot be read as value_list, it is string');
});
