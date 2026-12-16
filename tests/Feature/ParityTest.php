<?php

use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeKind;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Parity\AddressRecord;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Parity\CustomerRecord;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Parity\OrderRecord;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Parity\ProfileRecord;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Parity\TagLink;
use IonDonos\Reconcile\Tests\Fixtures\Data\Parity\CustomerRecord as DataCustomerRecord;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Status;

beforeEach(fn () => Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', pairOn: ['line_1'])
    ->relation('tags')->relation('profile'));

/**
 * @return list<array<string, mixed>>
 */
function parityOutline(Shape $shape): array
{
    return array_map(fn (Field $field): array => [
        'name' => $field->name,
        'type' => $field->type,
        'nullable' => $field->nullable,
        'itemType' => $field->itemType,
        'enum' => $field->enum,
        'rules' => array_map(fn (object $rule): string => $rule::class, $field->rules),
        'item' => $field->shape === null ? null : ['key' => $field->shape->key, 'fields' => parityOutline($field->shape)],
    ], $shape->fields);
}

it('lists the same field names, types and nullability for the model and the class at every depth', function (string $class) {
    expect(parityOutline(Reconcile::shape($class)))->toBe(parityOutline(Reconcile::shape(Customer::class)));
})->with([CustomerRecord::class, DataCustomerRecord::class]);

/**
 * @param  array<string, mixed>  $data
 */
function parityModel(array $data): Customer
{
    $customer = Customer::create(array_diff_key($data, array_flip(['orders', 'addresses', 'tags', 'profile'])) + ['name' => 'Jan']);

    foreach ($data['orders'] ?? [] as $order) {
        $customer->orders()->create($order);
    }

    foreach ($data['addresses'] ?? [] as $address) {
        $customer->addresses()->create($address);
    }

    foreach ($data['tags'] ?? [] as $tag) {
        Tag::query()->firstOrCreate(['id' => $tag['tag_id']], ['name' => 'tag '.$tag['tag_id']]);
        $customer->tags()->attach($tag['tag_id'], ['role' => $tag['role']]);
    }

    if (isset($data['profile'])) {
        $customer->profile()->create($data['profile']);
    }

    return $customer;
}

/**
 * Order ids come from the database, so the plain record reuses the ids of the saved model.
 *
 * @param  array<string, mixed>  $data
 */
function parityRecord(array $data, Customer $saved): CustomerRecord
{
    $born = $data['born_on'] ?? null;

    return new CustomerRecord(
        $data['name'] ?? 'Jan',
        $data['nickname'] ?? null,
        $data['email'] ?? null,
        $data['phone'] ?? null,
        (bool) ($data['vip'] ?? false),
        isset($data['status']) ? Status::from($data['status']) : null,
        $born === null ? null : new DateTimeImmutable($born),
        $data['settings'] ?? null,
        null,
        null,
        $saved->orders()->withoutGlobalScopes()->orderBy('id')->get()
            ->map(fn ($order): OrderRecord => new OrderRecord($order->id, $order->status, (bool) $order->archived))->all(),
        array_map(fn (array $a): AddressRecord => new AddressRecord($a['line_1'], $a['city']), $data['addresses'] ?? []),
        array_map(fn (array $t): TagLink => new TagLink($t['tag_id'], $t['role']), $data['tags'] ?? []),
        isset($data['profile']) ? new ProfileRecord($data['profile']['bio']) : null,
    );
}

function parityData(CustomerRecord $record): DataCustomerRecord
{
    return DataCustomerRecord::from([
        ...get_object_vars($record),
        'orders' => array_map(get_object_vars(...), $record->orders),
        'addresses' => array_map(get_object_vars(...), $record->addresses),
        'tags' => array_map(get_object_vars(...), $record->tags),
        'profile' => $record->profile === null ? null : get_object_vars($record->profile),
    ]);
}

/**
 * Added and removed list rows are compared by key only: the model side loads nothing else for them.
 */
function sameValues(Change $a, Change $b): bool
{
    $sameness = app(Sameness::class);

    return parityValue($a->field, $a->old, $b->old, $a->kind, $sameness, $a->path())
        && parityValue($a->field, $a->new, $b->new, $a->kind, $sameness, $a->path());
}

function parityValue(Field $field, mixed $a, mixed $b, ChangeKind $kind, Sameness $sameness, string $path): bool
{
    if ($a === null || $b === null) {
        return $a === $b;
    }

    if ($a instanceof Snapshot && $b instanceof Snapshot) {
        return $kind === ChangeKind::Changed ? paritySnapshot($a, $b, $path) : parityKey($a, $b, $field, $sameness, $path);
    }

    return $sameness->same($field, $a, $b, Customer::class, $path);
}

function parityKey(Snapshot $a, Snapshot $b, Field $list, Sameness $sameness, string $path): bool
{
    $item = $list->shape ?? throw new LogicException($path.' has no item shape');

    return (string) $sameness->itemKey($item, $a, Customer::class, $path) === (string) $sameness->itemKey($item, $b, Customer::class, $path);
}

function paritySnapshot(Snapshot $a, Snapshot $b, string $path): bool
{
    $sameness = app(Sameness::class);

    foreach ($a->shape->fields as $field) {
        if (! in_array($field->type, [FieldType::RecordList, FieldType::ValueList, FieldType::Record], true)) {
            if (! $sameness->same($field, $a->value($field->name), $b->value($field->name), Customer::class, $path.'.'.$field->name)) {
                return false;
            }

            continue;
        }

        throw new LogicException($path.'.'.$field->name.': nested records are not compared here');
    }

    return true;
}

dataset('parity scenarios', [
    'equal after trim and case' => [['name' => 'Jan ', 'email' => ' Jan@Example.nl '], ['name' => 'Jan', 'email' => 'jan@example.nl'], []],
    'a changed email' => [['email' => 'jan@example.nl'], ['email' => 'piet@example.nl'], ['email']],
    'vip as 1 against true' => [['vip' => 1], ['vip' => true], []],
    'vip left to the database default against false' => [[], ['vip' => false], []],
    'a status change' => [['status' => 'active'], ['status' => 'inactive'], ['status']],
    'the same born_on written two ways' => [['born_on' => '1990-05-17'], ['born_on' => '1990-05-17 00:00:00'], []],
    'another born_on' => [['born_on' => '1990-05-17'], ['born_on' => '1990-05-18'], ['born_on']],
    'settings with keys in another order' => [
        ['settings' => ['a' => 1, 'b' => ['x' => 1, 'y' => 2]]],
        ['settings' => ['b' => ['y' => 2, 'x' => 1], 'a' => 1]],
        [],
    ],
    'a changed setting' => [['settings' => ['a' => 1]], ['settings' => ['a' => 2]], ['settings']],
    'orders added and removed' => [
        ['orders' => [['status' => 'open'], ['status' => 'paid']]],
        ['orders' => [['status' => 'open']]],
        ['orders[#]', 'orders[#]', 'orders[#]'],
    ],
    'an address paired on line_1 with a city change' => [
        ['addresses' => [['line_1' => 'Main 1', 'city' => 'Utrecht'], ['line_1' => 'Side 2', 'city' => 'Delft']]],
        ['addresses' => [['line_1' => 'Main 1', 'city' => 'Zeist'], ['line_1' => 'Side 2', 'city' => 'Delft']]],
        ['addresses[Main 1].city'],
    ],
    'an address added and one removed' => [
        ['addresses' => [['line_1' => 'Main 1', 'city' => 'Utrecht']]],
        ['addresses' => [['line_1' => 'Side 2', 'city' => 'Delft']]],
        ['addresses[Main 1]', 'addresses[Side 2]'],
    ],
    'a tag role change and a tag added' => [
        ['tags' => [['tag_id' => 1, 'role' => 'buyer']]],
        ['tags' => [['tag_id' => 1, 'role' => 'owner'], ['tag_id' => 2, 'role' => null]]],
        ['tags[1].role', 'tags[2]'],
    ],
    'a profile bio change' => [['profile' => ['bio' => 'Hello']], ['profile' => ['bio' => 'Bye']], ['profile.bio']],
    'a profile on the after side only' => [[], ['profile' => ['bio' => 'Hello']], ['profile']],
    'a profile on the before side only' => [['profile' => ['bio' => 'Hello']], [], ['profile']],
]);

it('gives the same changes for a model, a plain class and a Data class', function (array $before, array $after, array $changed) {
    $modelBefore = parityModel($before);
    $modelAfter = parityModel($after);
    $recordBefore = parityRecord($before, $modelBefore);
    $recordAfter = parityRecord($after, $modelAfter);
    $fromModels = Reconcile::diff($modelBefore, $modelAfter);

    expect(array_map(fn (string $path): string => preg_replace('/^orders\[\d+\]/', 'orders[#]', $path), paths($fromModels)))->toBe($changed);

    foreach ([Reconcile::diff($recordBefore, $recordAfter), Reconcile::diff(parityData($recordBefore), parityData($recordAfter))] as $fromClasses) {
        expect(kinds($fromModels))->toBe(kinds($fromClasses));

        foreach ($fromModels as $i => $change) {
            expect(sameValues($change, $fromClasses->all()[$i]))->toBeTrue();
        }
    }
})->with('parity scenarios');

it('merges a Data class to the same values as a plain class', function (array $before, array $after) {
    $keep = parityRecord($before, parityModel($before));
    $other = parityRecord($after, parityModel($after));
    $plain = Reconcile::merge($keep, $other);
    $data = Reconcile::merge(parityData($keep), parityData($other));

    expect($data->picks())->toBe($plain->picks())
        ->and($data->result())->toEqual(parityData($plain->result()));
})->with('parity scenarios');
