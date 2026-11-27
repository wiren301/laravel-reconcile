<?php

use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeKind;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\ItemKey;
use IonDonos\Reconcile\Tests\Fixtures\Status;

describe('ChangeSet', function () {
    it('filters, finds and counts', function () {
        $changes = diff(
            customer(['name' => 'Jan', 'orders' => [['id' => 2, 'status' => 'paid']]]),
            customer(['name' => 'Piet', 'orders' => [['id' => 2, 'status' => 'shipped']]]),
        );

        expect($changes)->toHaveCount(2)
            ->and($changes->find('orders[2].status')?->new)->toBe('shipped')
            ->and($changes->find('email'))->toBeNull()
            ->and(paths($changes->filter(fn (Change $c): bool => str_starts_with($c->path(), 'orders'))))->toBe(['orders[2].status'])
            ->and(iterator_to_array($changes))->toHaveCount(2);
    });

    it('turns values into plain data', function () {
        $field = new Field('x', FieldType::Text, true);
        $added = customer(['orders' => [['id' => 7, 'status' => 'open']]])->value('orders')[0];

        $changes = new ChangeSet([
            new Change(['x'], ChangeKind::Changed, Status::Inactive, Status::Active, $field),
            new Change(['at'], ChangeKind::Changed, null, new DateTimeImmutable('2026-01-01 10:00:00+00:00'), $field),
            new Change(['orders', new ItemKey([7])], ChangeKind::Added, null, $added, $field),
        ]);

        expect($changes->toArray())->toBe([
            ['path' => 'x', 'kind' => 'changed', 'old' => 'inactive', 'new' => 'active'],
            ['path' => 'at', 'kind' => 'changed', 'old' => null, 'new' => '2026-01-01T10:00:00.000000+00:00'],
            ['path' => 'orders[7]', 'kind' => 'added', 'old' => null, 'new' => ['id' => 7, 'status' => 'open']],
        ]);
    });
});
