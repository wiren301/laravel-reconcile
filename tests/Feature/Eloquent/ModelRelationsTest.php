<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\DuplicateKey;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Address;
use IonDonos\Reconcile\Tests\Fixtures\Models\Comment;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\FilteredCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Label;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Profile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;
use IonDonos\Reconcile\Tests\Fixtures\Models\VendorNote;

beforeEach(fn () => Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('tags')
    ->relation('addresses', pairOn: ['line_1'])->relation('profile')->relation('comments')->relation('labels'));

it('adds one field per named relation after the columns, in naming order', function () {
    $describe = fn (Shape $shape): array => array_map(
        fn (Field $field): array => [$field->name, $field->type, $field->nullable],
        $shape->fields,
    );
    $shape = Reconcile::shape(Customer::class);

    expect(array_slice($describe($shape), 10))->toBe([
        ['orders', FieldType::RecordList, false],
        ['tags', FieldType::RecordList, false],
        ['addresses', FieldType::RecordList, false],
        ['profile', FieldType::Record, true],
        ['comments', FieldType::RecordList, false],
        ['labels', FieldType::RecordList, false],
    ]);
});

it('shapes the items of each kind of relation', function (string $relation, string $name, array $fields, array $key) {
    $item = Reconcile::shape(Customer::class)->field($relation)->shape;

    expect($item->name)->toBe($name)
        ->and(array_map(fn (Field $field): array => [$field->name, $field->type, $field->nullable], $item->fields))->toBe($fields)
        ->and($item->key)->toBe($key);
})->with([
    'has-many' => ['orders', Order::class, [['id', FieldType::Integer, false], ['status', FieldType::Text, false], ['archived', FieldType::Boolean, false]], ['id']],
    'has-one' => ['profile', Profile::class, [['bio', FieldType::Text, true]], []],
    'morph-many' => ['comments', Comment::class, [['id', FieldType::Integer, false], ['body', FieldType::Text, false]], ['id']],
    'belongs-to-many' => ['tags', 'customer_tag', [['tag_id', FieldType::Integer, false], ['role', FieldType::Text, true]], ['tag_id']],
    'morph-to-many' => ['labels', 'labelables', [['label_id', FieldType::Integer, false]], ['label_id']],
]);

it('lists every row holding the key, including soft-deleted and scope-hidden ones', function () {
    $c = Customer::create(['name' => 'a']);
    $c->orders()->createMany([['status' => 'open'], ['status' => 'paid', 'archived' => true]]);
    $c->orders()->first()->delete();
    expect(app(ModelDescriber::class)->snapshot($c)->value('orders'))->toHaveCount(2);
});

it('loads every compared field of every row for a single record', function () {
    $c = Customer::create(['name' => 'a']);
    $order = $c->orders()->create(['status' => 'open']);
    $c->profile()->create(['bio' => 'x']);
    $snapshot = app(ModelDescriber::class)->snapshot($c);
    expect($snapshot->value('orders')[0]->values)->toEqual(['id' => $order->id, 'status' => 'open', 'archived' => 0])
        ->and($snapshot->value('profile')->values)->toBe(['bio' => 'x']);
});

it('keeps the stored row, with its own key, as the source of each item', function () {
    $c = Customer::create(['name' => 'a']);
    $address = $c->addresses()->create(['line_1' => 'Main 1', 'city' => 'Utrecht']);
    $profile = $c->profile()->create(['bio' => 'x']);
    $snapshot = app(ModelDescriber::class)->snapshot($c);
    expect($snapshot->value('addresses')[0]->source->is($address))->toBeTrue()
        ->and($snapshot->value('profile')->source->is($profile))->toBeTrue();
});

it('gives a pivot row no source, because it is no record of its own', function () {
    $c = Customer::create(['name' => 'a']);
    $c->tags()->attach(Tag::create(['name' => 'x']));
    expect(app(ModelDescriber::class)->snapshot($c)->value('tags')[0]->source)->toBeNull();
});

it('lists rows in the order of their keys', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['city']);
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a'])];
    $b->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'Utrecht'], ['line_1' => 'Side 2', 'city' => 'Gouda']]);
    expect(paths(Reconcile::diff($a, $b)))->toBe(['addresses[Gouda]', 'addresses[Utrecht]']);
});

it('keys pivot rows by the related key and compares their columns', function () {
    [$a, $b, $tag] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b']), Tag::create(['name' => 'x'])];
    $a->tags()->attach($tag, ['role' => 'buyer']);
    $b->tags()->attach($tag, ['role' => 'owner']);
    expect(paths(Reconcile::diff($a, $b)))->toContain("tags[{$tag->id}].role");
});

it('pairs on named columns and on has-one', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $a->addresses()->create(['line_1' => 'Main 1', 'city' => 'Utrecht']);
    $b->addresses()->create(['line_1' => 'Main 1', 'city' => 'Gouda']);
    $a->profile()->create(['bio' => 'x']);
    $b->profile()->create(['bio' => 'y']);
    expect(paths(Reconcile::diff($a, $b)))->toContain('addresses[Main 1].city', 'profile.bio');
});

it('pairs rows the way the diff does, not by their stored text', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a'])];
    $a->addresses()->create(['line_1' => 'Main 1', 'city' => 'Utrecht']);
    $b->addresses()->create(['line_1' => ' Main 1 ', 'city' => 'Gouda']);
    expect(kinds(Reconcile::diff($a, $b)))->toBe(['addresses[Main 1].city' => 'changed']);
});

it('stops on two rows with the same key, paired or not', function (bool $paired) {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a'])];
    $a->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'x'], ['line_1' => 'Main 1 ', 'city' => 'y']]);
    $b->addresses()->create(['line_1' => $paired ? 'Main 1' : 'Side 2', 'city' => 'x']);
    expect(fn () => Reconcile::diff($a, $b))->toThrow(DuplicateKey::class, 'addresses');
})->with([true, false]);

it('sees a has-one on one side as one change', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $b->profile()->create(['bio' => 'x']);
    expect(kinds(Reconcile::diff($a, $b)))->toMatchArray(['profile' => 'changed']);
});

it('finds morph rows through an enforced morph map', function () {
    Relation::enforceMorphMap(['customer' => Customer::class, 'tag' => Tag::class]);
    $c = Customer::create(['name' => 'a']);
    $c->comments()->create(['body' => 'hi']);
    expect(app(ModelDescriber::class)->snapshot($c)->value('comments'))->toHaveCount(1);
});

it('leaves out rows another model type holds under the same id', function () {
    $c = Customer::create(['name' => 'a']);
    Comment::create(['commentable_type' => Tag::class, 'commentable_id' => $c->id, 'body' => 'not mine']);
    DB::table('labelables')->insert(['label_id' => Label::create(['name' => 'x'])->id, 'labelable_type' => Tag::class, 'labelable_id' => $c->id]);
    $snapshot = app(ModelDescriber::class)->snapshot($c);
    expect($snapshot->value('comments'))->toBe([])->and($snapshot->value('labels'))->toBe([]);
});

it('gives an unsaved record no rows, not the rows without a parent', function () {
    Vendor::$configure = fn (Reconciliation $r) => $r->relation('notes');
    VendorNote::create();
    expect(app(ModelDescriber::class)->snapshot(new Vendor(vendorRow()))->value('notes'))->toBe([]);
});

it('leaves the passed record alone when a relation reads another relation', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('ordersOfMerged');
    Customer::create(['name' => 'first']);
    $mine = Customer::create(['name' => 'mine']);
    [$a, $b] = [Customer::create(['name' => 'a', 'merged_into_id' => $mine->id]), Customer::create(['name' => 'b'])];
    app(ModelDescriber::class)->snapshot($a);
    Reconcile::diff($a, $b);
    expect($a->getRelations())->toBe([])->and($a->mergedInto->is($mine))->toBeTrue();
});

it('leaves a relation the caller already loaded right when a relation reads through it', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('ordersOfMerged');
    Customer::create(['name' => 'first']);
    $top = Customer::create(['name' => 'top']);
    $mine = Customer::create(['name' => 'mine', 'merged_into_id' => $top->id]);
    $customer = Customer::create(['name' => 'a', 'merged_into_id' => $mine->id])->load('mergedInto');
    app(ModelDescriber::class)->snapshot($customer);
    expect($customer->mergedInto->is($mine))->toBeTrue()->and($customer->mergedInto->mergedInto->is($top))->toBeTrue();
});

it('judges a filter by the rows the record itself points at', function (bool $vip, array $columns) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('ordersFilteredForVip');
    Customer::create(['name' => 'first', 'vip' => ! $vip]);
    $mine = Customer::create(['name' => 'mine', 'vip' => $vip]);
    $customer = Customer::query()->findOrFail(Customer::create(['name' => 'a', 'merged_into_id' => $mine->id])->id, $columns);
    $snapshot = fn () => app(ModelDescriber::class)->snapshot($customer);
    $vip ? expect($snapshot)->toThrow(CannotDescribe::class, 'filtered relation') : expect($snapshot()->value('ordersFilteredForVip'))->toBe([]);
})->with([
    'filtered for this record' => [true, ['*']],
    'not filtered for this record' => [false, ['*']],
    'filtered, partly loaded' => [true, ['id', 'name']],
]);

it('reads a partly loaded record when the app forbids missing attributes', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('tagsByPhone');
    Customer::create(['name' => 'a', 'phone' => '0612345678']);
    Tag::create(['name' => '0612345678']);
    $partial = Customer::query()->firstOrFail(['id', 'name']);
    Model::preventAccessingMissingAttributes();

    try {
        $rows = app(ModelDescriber::class)->snapshot($partial)->value('tagsByPhone');
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect($rows)->toHaveCount(1);
});

it('finds rows that point at a column the record was loaded without', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('tagsByPhone');
    Customer::create(['name' => 'a', 'phone' => '0612345678']);
    $tag = Tag::create(['name' => '0612345678']);
    $partial = Customer::query()->firstOrFail(['id', 'name']);
    expect(app(ModelDescriber::class)->snapshot($partial)->value('tagsByPhone')[0]->source->is($tag))->toBeTrue()
        ->and(kinds(Reconcile::diff($partial, Customer::create(['name' => 'a', 'phone' => '0612345678']))))->toBe([])
        ->and(kinds(Reconcile::diff($partial, Customer::create(['name' => 'a']))))->toBe(['phone' => 'changed', "tagsByPhone[{$tag->id}]" => 'removed']);
});

it('refuses a stored record loaded without the key its rows point at', function () {
    Customer::create(['name' => 'a'])->orders()->create(['status' => 'open']);
    $columns = array_slice(fieldNames(Customer::class), 0, 10);
    expect(fn () => app(ModelDescriber::class)->snapshot(Customer::query()->firstOrFail($columns)))->toThrow(CannotDescribe::class, 'orders');
});

it('reads pivot columns through the casts of a custom pivot class', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('sealedTags');
    [$a, $b, $tag] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a']), Tag::create(['name' => 'x'])];
    $a->sealedTags()->attach($tag, ['role' => 'buyer']);
    $b->sealedTags()->attach($tag, ['role' => 'buyer']);
    expect(DB::table('customer_tag')->distinct()->count('role'))->toBe(2)
        ->and(Reconcile::diff($a, $b)->isEmpty())->toBeTrue();
});

it('leaves out the timestamps a pivot keeps for itself, whatever their names', function (string $relation, array $columns) {
    Schema::table('customer_tag', fn (Blueprint $table) => array_map(fn (string $column) => $table->timestamp($column)->nullable(), $columns));
    Customer::$configure = fn (Reconciliation $r) => $r->relation($relation);
    [$a, $b, $tag] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a']), Tag::create(['name' => 'x'])];
    $a->{$relation}()->attach($tag, ['role' => 'buyer']);
    $this->travel(1)->days();
    $b->{$relation}()->attach($tag, ['role' => 'buyer']);
    expect(DB::table('customer_tag')->distinct()->count($columns[0]))->toBe(2)
        ->and(paths(Reconcile::diff($a, $b)))->toBe([]);
})->with([['stampedTags', ['created_at', 'updated_at']], ['customStampedTags', ['linked_at', 'relinked_at']]]);

it('keeps a pivot timestamp the model asked for by name', function () {
    Schema::table('customer_tag', fn (Blueprint $table) => $table->timestamps());
    Customer::$configure = fn (Reconciliation $r) => $r->relation('datedTags');
    $item = Reconcile::shape(Customer::class)->field('datedTags')->shape;
    expect(array_map(fn (Field $field): string => $field->name, $item->fields))->toBe(['tag_id', 'created_at']);
});

it('loads only keys for rows that do not pair', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $b->orders()->create(['status' => 'open']);
    DB::enableQueryLog();
    Reconcile::diff($a, $b);
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'from "orders"') && str_contains($q, '"status"')))->toBeEmpty();
});

it('loads compared fields for the paired rows only', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $a->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'x'], ['line_1' => 'Side 2', 'city' => 'x']]);
    $b->addresses()->create(['line_1' => 'Main 1', 'city' => 'y']);
    [$left, $right] = app(ModelDescriber::class)->snapshotPair($a, $b);
    $values = fn (Snapshot $snapshot): array => array_map(fn (Snapshot $item): array => $item->values, $snapshot->value('addresses'));
    expect($values($left))->toBe([['line_1' => 'Main 1', 'city' => 'x'], ['line_1' => 'Side 2']])
        ->and($values($right))->toBe([['line_1' => 'Main 1', 'city' => 'y']]);
});

it('loads many paired rows in batches, so no query runs out of variables', function () {
    [$a, $b] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'a'])];
    foreach ([[$a, 'x'], [$b, 'y']] as [$customer, $city]) {
        Address::insert(array_map(fn (int $i): array => ['customer_id' => $customer->id, 'line_1' => "Main {$i}", 'city' => $city], range(1, 501)));
    }
    DB::enableQueryLog();
    $changes = Reconcile::diff($a, $b);
    expect($changes)->toHaveCount(501)
        ->and($changes->find('addresses[Main 501].city')?->new)->toBe('y')
        ->and(collect(DB::getQueryLog())->max(fn (array $query): int => count($query['bindings'])))->toBe(501);
});

it('refuses a filtered relation and an unsupported type', function (string $relation, string $message) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation($relation);
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, $message);
})->with([['paidOrders', 'paidOrders'], ['referrer', 'referrer']]);

it('refuses a has-one that picks one row of many', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('latestOrder');
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, 'latestOrder');
});

it('refuses a pivot filter', function (string $relation) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation($relation);
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, 'names a filtered relation; name the base relation');
})->with(['buyerTags', 'ownedTags']);

it('refuses a filter on the very column that links the rows', function (string $relation) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation($relation);
    expect(fn () => Reconcile::shape(FilteredCustomer::class))->toThrow(CannotDescribe::class, "{$relation}, it names a filtered relation");
})->with(['keyedOrders', 'keyedProfile', 'typedComments', 'typedAvatar', 'keyedTags', 'typedLabels']);

it('refuses a custom relation that links its rows another way', function (string $relation) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation($relation);
    expect(fn () => Reconcile::shape(FilteredCustomer::class))->toThrow(CannotDescribe::class, "{$relation}, it names a filtered relation");
})->with(['ordersLinkedByStatus', 'ordersLinkedByList', 'ordersLinkedByGroup']);

it('refuses a pivot column that is an expression, not a stored value', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('computedTags');
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, 'computedTags');
});

it('refuses a name that is not a relation', function (string $name) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation($name);
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, "cannot describe {$name}, it is not a relation");
})->with(['nowhere', 'getTable']);

it('refuses pairOn on a has-one', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('profile', pairOn: ['bio']);
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, 'profile');
});

it('refuses pairing on nothing or on a column the rows do not have', function (array $pairOn, string $message) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: $pairOn);
    expect(fn () => Reconcile::shape(Customer::class))->toThrow(CannotDescribe::class, $message);
})->with([[[], 'addresses'], [['postcode'], 'postcode']]);

it('refuses a has-one holding more than one row', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('avatar');
    $c = Customer::create(['name' => 'a']);
    $c->avatar()->createMany([['path' => 'a.png'], ['path' => 'b.png']]);
    expect(fn () => app(ModelDescriber::class)->snapshot($c))->toThrow(CannotDescribe::class, 'avatar');
});
