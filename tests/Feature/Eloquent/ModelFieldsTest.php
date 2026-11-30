<?php

use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Support\Facades\DB;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\AccountEntry;
use IonDonos\Reconcile\Tests\Fixtures\Models\CountedOrder;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Status;

it('takes a model\'s fields from its columns, leaving out keys, timestamps and hidden ones', function () {
    expect(fieldNames(Customer::class))->toBe(['name', 'nickname', 'email', 'phone', 'vip', 'status', 'born_on', 'settings', 'private_note', 'merged_into_id']);
});

it('leaves out the mark column and ignored ones, and brings back an included hidden one', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id')->ignore('phone')->include('secret');
    expect(fieldNames(Customer::class))->toBe(['name', 'nickname', 'email', 'vip', 'status', 'born_on', 'settings', 'secret', 'private_note']);
});

it('types fields from casts first, then columns', function () {
    $shape = Reconcile::shape(Customer::class);
    expect($shape->field('vip')->type)->toBe(FieldType::Boolean)
        ->and($shape->field('status')->enum)->toBe(Status::class)
        ->and($shape->field('born_on')->type)->toBe(FieldType::DateTime)
        ->and($shape->field('settings')->type)->toBe(FieldType::Json)
        ->and($shape->field('name')->nullable)->toBeFalse()
        ->and(Reconcile::shape(AccountEntry::class)->field('amount')->type)->toBe(FieldType::Integer);
});

it('reads stored values, not accessors or custom casts', function () {
    $customer = Customer::create(['name' => 'jan', 'nickname' => 'jj']);
    $snapshot = app(ModelDescriber::class)->snapshot($customer->fresh());
    expect($snapshot->value('name'))->toBe('jan')->and($snapshot->value('nickname'))->toBe('jj');
});

it('reads built-in and enum casts through the model', function () {
    $customer = Customer::create(['name' => 'jan', 'vip' => true, 'status' => Status::Active, 'settings' => ['a' => 1], 'private_note' => 'hi']);
    $snapshot = app(ModelDescriber::class)->snapshot($customer->fresh());
    expect($snapshot->value('vip'))->toBeTrue()
        ->and($snapshot->value('status'))->toBe(Status::Active)
        ->and($snapshot->value('settings'))->toBe(['a' => 1])
        ->and($snapshot->value('private_note'))->toBe('hi')
        ->and($snapshot->value('born_on'))->toBeNull();
});

it('compares encrypted values after decryption', function () {
    [$a, $b] = [Customer::create(['name' => 'a', 'private_note' => 'hello']), Customer::create(['name' => 'a', 'private_note' => 'hello'])];
    expect(Reconcile::diff($a->fresh(), $b->fresh())->find('private_note'))->toBeNull();
});

it('finds no change for case and spaces in an email', function () {
    [$a, $b] = [Customer::create(['name' => 'a', 'email' => 'Jan@X.nl ']), Customer::create(['name' => 'a', 'email' => 'jan@x.nl'])];
    expect(Reconcile::diff($a->fresh(), $b->fresh())->isEmpty())->toBeTrue();
});

it('compares a model without the trait by its fields', function () {
    expect(paths(Reconcile::diff(Tag::create(['name' => 'a']), Tag::create(['name' => 'b']))))->toBe(['name']);
});

it('supports a model by instance or class name only', function () {
    expect(app(ModelDescriber::class)->supports(Customer::class))->toBeTrue()
        ->and(app(ModelDescriber::class)->supports(new Customer))->toBeTrue()
        ->and(app(ModelDescriber::class)->supports(stdClass::class))->toBeFalse();
});

it('refuses retiring by mark without a mark column', function (?string $column) {
    Customer::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, $column);
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotMerge::class, Customer::class);
})->with([null, '']);

it('sees the database default of a record diffed right after it was created', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a', 'vip' => true])];
    $change = Reconcile::diff($a, $b)->find('vip');
    expect($change?->old)->toBeFalse()->and($change?->new)->toBeTrue();
});

it('reads a column the record was loaded without from the database', function () {
    Customer::create(['name' => 'a', 'phone' => '0612345678']);
    $partial = Customer::query()->select('id', 'name')->firstOrFail();
    $other = Customer::create(['name' => 'a', 'phone' => '0699999999']);
    expect(app(ModelDescriber::class)->snapshot($partial)->value('phone'))->toBe('0612345678')
        ->and(Reconcile::diff($partial, $other)->find('phone')?->old)->toBe('0612345678');
});

it('never changes the record it reads, and keeps its unsaved changes', function () {
    Customer::create(['name' => 'a', 'phone' => '0612345678', 'settings' => ['a' => 1]]);
    $partial = Customer::query()->select('id', 'name')->firstOrFail()->mergeCasts(['settings' => AsCollection::class]);
    $partial->name = 'b';
    $snapshot = app(ModelDescriber::class)->snapshot($partial);
    Reconcile::diff($partial, Customer::create(['name' => 'c']));
    expect($snapshot->value('name'))->toBe('b')
        ->and($snapshot->value('settings'))->toEqual(collect(['a' => 1]))
        ->and($partial->getAttributes())->toBe(['id' => $partial->id, 'name' => 'b'])
        ->and($partial->getRawOriginal())->toBe(['id' => $partial->id, 'name' => 'a']);
});

it('gives the stored values of the described columns, without casts', function () {
    $customer = Customer::create(['name' => 'a', 'settings' => ['a' => 1], 'private_note' => 'hi']);
    $raw = app(ModelDescriber::class)->rawValues(Customer::query()->select('id', 'name')->firstOrFail());
    expect(array_keys($raw))->toBe(fieldNames(Customer::class))
        ->and($raw['vip'])->toBe(0)
        ->and($raw['settings'])->toBe('{"a":1}')
        ->and($raw['private_note'])->toBe($customer->getRawOriginal('private_note'));
});

it('asks the database only for the columns that are missing', function (array $columns, array $queries) {
    Customer::create(['name' => 'a']);
    $customer = Customer::query()->firstOrFail($columns);
    Reconcile::shape(Customer::class);
    DB::enableQueryLog();
    app(ModelDescriber::class)->snapshot($customer);
    expect(array_column(DB::getQueryLog(), 'query'))->toBe($queries);
})->with([
    'none' => [['*'], []],
    'two' => [
        ['id', 'name', 'nickname', 'email', 'vip', 'status', 'born_on', 'settings', 'private_note'],
        ['select "phone", "merged_into_id" from "customers" where "id" = ? limit 1'],
    ],
]);

it('asks only for the missing columns of a model that always counts a relation', function () {
    Customer::create(['name' => 'a'])->orders()->create(['status' => 'open']);
    $partial = DB::table('orders')->first(['id', 'customer_id', 'archived']);
    $order = (new CountedOrder)->newFromBuilder($partial);
    Reconcile::shape(CountedOrder::class);
    DB::enableQueryLog();
    expect(app(ModelDescriber::class)->snapshot($order)->value('status'))->toBe('open')
        ->and(array_column(DB::getQueryLog(), 'query'))->toBe(['select "status" from "orders" where "id" = ? limit 1']);
});

it('reads a missing column where the record was written, not from a replica that lags', function () {
    $replica = new PDO('sqlite::memory:');
    $replica->exec(DB::table('sqlite_master')->where('name', 'customers')->value('sql'));
    DB::connection()->setReadPdo($replica);

    try {
        $vip = app(ModelDescriber::class)->snapshot(Customer::create(['name' => 'a']))->value('vip');
    } finally {
        DB::connection()->setReadPdo(null);
    }

    expect($vip)->toBeFalse();
});

it('reads the missing columns of a soft-deleted or scope-hidden record', function () {
    $customer = Customer::create(['name' => 'a']);
    $order = $customer->orders()->create(['status' => 'open', 'archived' => true]);
    $order->delete();
    $partial = Order::query()->withoutGlobalScopes()->select('id')->firstOrFail();
    expect(app(ModelDescriber::class)->snapshot($partial)->value('status'))->toBe('open');
});

it('finds the stored record by the key it is stored under', function () {
    Customer::create(['name' => 'a', 'phone' => '0612345678']);
    $partial = Customer::query()->firstOrFail(['id', 'name']);
    $partial->id = 99;
    expect(app(ModelDescriber::class)->snapshot($partial)->value('phone'))->toBe('0612345678');
});

it('reads a record from within its created event', function () {
    $vip = null;
    Customer::created(function (Customer $customer) use (&$vip) {
        $vip = app(ModelDescriber::class)->snapshot($customer)->value('vip');
    });
    Customer::create(['name' => 'a']);
    expect($vip)->toBeFalse();
});

it('refuses a partly loaded record it cannot find in the database', function (array $columns, string $message) {
    Customer::create(['name' => 'Jansen']);
    $partial = Customer::query()->firstOrFail($columns);
    DB::table('customers')->delete();
    expect(fn () => app(ModelDescriber::class)->snapshot($partial))->toThrow(function (CannotDescribe $e) use ($message) {
        expect($e->getMessage())->toContain(Customer::class, $message)->not->toContain('Jansen');
    });
})->with([
    'loaded without its key' => [['name'], 'without its id'],
    'no longer stored' => [['id', 'name'], 'no longer in the database'],
]);

it('reads an unsaved record as it is, without a query', function () {
    $customer = new Customer(['name' => 'a']);
    Reconcile::shape(Customer::class);
    DB::enableQueryLog();
    expect(app(ModelDescriber::class)->snapshot($customer)->value('vip'))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);
});
