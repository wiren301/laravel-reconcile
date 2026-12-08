<?php

use IonDonos\Reconcile\Core\Change;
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

it('shows two composite keys that only differ in where a value ends as two paths', function () {
    $paths = array_map(strval(...), [new ItemKey(['a,b', 'c']), new ItemKey(['a', 'b,c']), new ItemKey(['a\\', 'b,c']), new ItemKey(['a\\,b', 'c'])]);
    expect($paths)->toBe(['a\\,b,c', 'a,b\\,c', 'a\\\\,b\\,c', 'a\\\\\\,b,c']);
});

it('shows a key with one value as it is', function () {
    expect((string) new ItemKey(['Main 1, \\ Utrecht']))->toBe('Main 1, \\ Utrecht');
});

it('tells keys apart that are not valid text', function () {
    expect((new ItemKey(["\xff"]))->id())->not->toBe((new ItemKey(["\xfe"]))->id());
});

it('tells the same key in two groups apart, in its id, its path and its label', function () {
    [$plain, $grouped] = [new ItemKey(['x', 1]), new ItemKey(['x', 1], 'trashed')];
    expect($grouped->id())->not->toBe($plain->id())->and([$plain->label(), $grouped->label()])->toBe(['x,1', 'x,1 (trashed)'])
        ->and([Change::render(['rows', $plain, 'name']), Change::render(['rows', $grouped, 'name'])])->toBe(['rows[x,1].name', 'rows:trashed[x,1].name'])
        ->and((new ItemKey(["\xff"], 'trashed'))->id())->not->toBe((new ItemKey(["\xff"]))->id());
});
