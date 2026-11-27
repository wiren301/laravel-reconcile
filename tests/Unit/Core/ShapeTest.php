<?php

use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\ItemKey;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Exceptions\CannotDescribe;

it('finds a field by name and refuses an unknown one', function () {
    $shape = new Shape('Customer', [new Field('name', FieldType::Text, false)]);
    expect($shape->field('name')->type)->toBe(FieldType::Text)
        ->and(fn () => $shape->field('nope'))->toThrow(CannotDescribe::class, 'nope');
});

it('shows a composite key joined and pairs on its JSON form', function () {
    $key = new ItemKey(['NL', '1234AB']);
    expect((string) $key)->toBe('NL,1234AB')->and($key->id())->toBe('["NL","1234AB"]');
});

it('keeps integer key values', function () {
    $key = new ItemKey([7, 'a']);
    expect((string) $key)->toBe('7,a')->and($key->id())->toBe('[7,"a"]');
});
