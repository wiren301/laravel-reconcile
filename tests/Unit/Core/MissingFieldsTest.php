<?php

use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\FillBlanks;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\InvalidPick;
use IonDonos\Reconcile\Exceptions\UnreadableValue;

function without(Snapshot $snapshot, string ...$fields): Snapshot
{
    return new Snapshot(
        $snapshot->shape,
        array_diff_key($snapshot->values, array_flip($fields)),
        $snapshot->source,
        $snapshot->group,
        array_values($fields),
    );
}

it('reports a value that comes in for a field that was not given as added', function () {
    expect(diff(without(customer([]), 'email'), customer(['email' => 'a@x.nl']))->toArray())
        ->toBe([['path' => 'email', 'kind' => 'added', 'old' => null, 'new' => 'a@x.nl']]);
});

it('finds no change in a field that the new side does not give', function (array $values) {
    $field = array_key_first($values);
    expect(diff(customer($values), without(customer([]), $field))->isEmpty())->toBeTrue()
        ->and(diff(without(customer([]), $field), without(customer([]), $field))->isEmpty())->toBeTrue();
})->with([
    'a text' => [['email' => 'a@x.nl']],
    'a record' => [['address' => ['line' => 'Main 1', 'city' => 'Gouda']]],
    'a list of records' => [['orders' => [['id' => 1, 'status' => 'open']]]],
    'a list of values' => [['tags' => ['vip']]],
]);

it('finds no change when only an empty value comes in', function (string $field, mixed $empty) {
    expect(diff(without(customer([]), $field), customer([$field => $empty]))->isEmpty())->toBeTrue();
})->with([['email', null], ['email', ' '], ['address', null], ['orders', []], ['tags', []]]);

it('finds no change when an empty text comes in for a field that has to have one', function () {
    $shape = new Shape('Customer', [new Field('name', FieldType::Text, false)]);
    expect(diff(new Snapshot($shape, [], missing: ['name']), new Snapshot($shape, ['name' => '']))->isEmpty())->toBeTrue();
});

it('reports a zero and a no that come in as added', function (FieldType $type, mixed $value) {
    $shape = new Shape('Customer', [new Field('value', $type, false)]);
    expect(kinds(diff(new Snapshot($shape, [], missing: ['value']), new Snapshot($shape, ['value' => $value]))))->toBe(['value' => 'added']);
})->with([[FieldType::Integer, 0], [FieldType::Decimal, '0.00'], [FieldType::Boolean, false], [FieldType::Json, []]]);

it('reports a record that comes in as one added value, and list items one by one', function () {
    $after = customer(['address' => ['line' => 'Main 1', 'city' => 'Gouda'], 'orders' => [['id' => 1, 'status' => 'open'], ['id' => 2, 'status' => 'paid']], 'tags' => ['vip']]);
    expect(kinds(diff(without(customer([]), 'address', 'orders', 'tags'), $after)))
        ->toBe(['address' => 'added', 'orders[1]' => 'added', 'orders[2]' => 'added', 'tags[vip]' => 'added']);
});

it('goes by what is given inside a record and a list item too', function () {
    $address = customer(['address' => ['line' => 'Main 1', 'city' => 'Gouda']]);
    $order = customer(['orders' => [['id' => 1, 'status' => 'open']]]);
    $noCity = customer(['address' => null, 'orders' => []]);
    $noCity = new Snapshot($noCity->shape, [...$noCity->values, 'address' => without($address->value('address'), 'city'), 'orders' => [without($order->value('orders')[0], 'status')]]);
    $full = customer(['address' => ['line' => 'Main 1', 'city' => 'Gouda'], 'orders' => [['id' => 1, 'status' => 'open']]]);

    expect(kinds(diff($noCity, $full)))->toBe(['address.city' => 'added', 'orders[1].status' => 'added'])
        ->and(diff($full, $noCity)->isEmpty())->toBeTrue();
});

it('still stops on a value it cannot read', function () {
    $shape = new Shape('Customer', [new Field('age', FieldType::Integer, false)]);
    expect(fn () => diff(new Snapshot($shape, [], missing: ['age']), new Snapshot($shape, ['age' => 'old'])))
        ->toThrow(UnreadableValue::class, 'Customer: the value at age cannot be read as integer')
        ->and(fn () => diff(new Snapshot($shape, [], missing: ['age']), new Snapshot($shape, ['age' => null])))
        ->toThrow(UnreadableValue::class, 'age is null')
        ->and(fn () => diff(without(customer([]), 'address'), new Snapshot(customerShape(), [...customer([])->values, 'address' => 'Main 1'])))
        ->toThrow(UnreadableValue::class, 'address has to be a Snapshot');
});

it('leaves a field that is not given out of the array of a record', function () {
    $order = without(customer(['orders' => [['id' => 1, 'status' => 'open']]])->value('orders')[0], 'status');
    $after = new Snapshot(customerShape(), [...customer([])->values, 'orders' => [$order]]);
    expect(diff(customer([]), $after)->toArray())->toBe([['path' => 'orders[1]', 'kind' => 'added', 'old' => null, 'new' => ['id' => 1]]]);
});

it('takes what comes in by default, and can leave it', function () {
    $keep = without(customer([]), 'email');
    $other = customer(['email' => 'a@x.nl']);
    $plan = MergePlan::make($keep, $other, diff($keep, $other), new FillBlanks, new Sameness);

    expect($plan->picks())->toBe(['email' => 'take'])
        ->and($plan->pick('email', Choice::Leave)->picks())->toBe(['email' => 'leave'])
        ->and(fn () => $plan->pick('email', Choice::Keep))->toThrow(InvalidPick::class, 'email');
});
