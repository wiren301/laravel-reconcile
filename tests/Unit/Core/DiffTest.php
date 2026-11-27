<?php

use IonDonos\Reconcile\Core\Diff;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\ClassMismatch;
use IonDonos\Reconcile\Exceptions\DuplicateKey;

describe('Diff', function () {
    it('finds nothing when the values are the same by the rules', function () {
        expect(diff(customer(['name' => ' Jan ']), customer(['name' => 'Jan']))->isEmpty())->toBeTrue();
    });

    it('lists changes in shape order with their stored values', function () {
        $changes = diff(customer(['name' => 'Jan', 'email' => 'a@x.nl']), customer(['name' => 'Piet', 'email' => 'b@x.nl']));
        expect($changes->toArray())->toBe([
            ['path' => 'name', 'kind' => 'changed', 'old' => 'Jan', 'new' => 'Piet'],
            ['path' => 'email', 'kind' => 'changed', 'old' => 'a@x.nl', 'new' => 'b@x.nl'],
        ]);
    });

    it('walks a nested record, and treats a null side as one change', function () {
        expect(paths(diff(customer(['address' => ['line' => 'Main 1', 'city' => 'Utrecht']]), customer(['address' => ['line' => 'Main 1', 'city' => 'Gouda']]))))->toBe(['address.city'])
            ->and(paths(diff(customer(['address' => null]), customer(['address' => ['line' => 'Main 1', 'city' => 'Gouda']]))))->toBe(['address'])
            ->and(diff(customer(['address' => null]), customer([]))->isEmpty())->toBeTrue();
    });

    it('pairs list items by key', function () {
        $before = customer(['orders' => [['id' => 1, 'status' => 'open'], ['id' => 2, 'status' => 'paid']]]);
        $after = customer(['orders' => [['id' => '2', 'status' => 'shipped'], ['id' => 3, 'status' => 'open']]]);
        expect(kinds(diff($before, $after)))->toBe(['orders[1]' => 'removed', 'orders[2].status' => 'changed', 'orders[3]' => 'added']);
    });

    it('pairs on a composite key', function () {
        expect(paths(diff(
            customer(['postcodes' => [['country' => 'NL', 'zip' => '1234AB', 'note' => 'a']]]),
            customer(['postcodes' => [['country' => 'NL', 'zip' => '1234AB', 'note' => 'b']]]),
        )))->toBe(['postcodes[NL,1234AB].note']);
    });

    it('compares plain value lists as sets', function () {
        expect(kinds(diff(customer(['tags' => ['vip', 'new']]), customer(['tags' => ['new', 'gold']]))))
            ->toBe(['tags[vip]' => 'removed', 'tags[gold]' => 'added']);
    });

    it('refuses a duplicate key', function (array $values) {
        diff(customer($values), customer([]));
    })->with([
        [['orders' => [['id' => 1, 'status' => 'a'], ['id' => '1', 'status' => 'b']]]],
        [['postcodes' => [['country' => 'NL', 'zip' => '1234AB', 'note' => 'a'], ['country' => 'NL', 'zip' => '1234AB', 'note' => 'b']]]],
        [['tags' => ['vip', 'vip']]],
    ])->throws(DuplicateKey::class, 'Customer');

    it('refuses two different kinds of record', function () {
        (new Diff(new Sameness))->between(customer([]), new Snapshot(new Shape('Order', []), []));
    })->throws(ClassMismatch::class, 'Order');

    it('names a list field that has no item shape', function () {
        $shape = new Shape('Customer', [new Field('orders', FieldType::RecordList, false)]);
        $snapshot = new Snapshot($shape, ['orders' => []]);

        diff($snapshot, $snapshot);
    })->throws(CannotDescribe::class, 'Customer: cannot describe orders');
});
