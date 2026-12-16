<?php

use IonDonos\Reconcile\Log\LogValue;
use IonDonos\Reconcile\Tests\Fixtures\Status;

it('makes a value that JSON can hold', function (mixed $value, mixed $expected) {
    expect(LogValue::of($value))->toBe($expected)
        ->and(json_encode($expected))->not->toBeFalse();
})->with([
    'nothing' => [null, null],
    'a yes or no' => [false, false],
    'a number' => [1.5, 1.5],
    'infinity' => [INF, 'INF'],
    'text' => ['Zoë', 'Zoë'],
    'one byte' => ["\xff", 'binary data, 1 byte'],
    'a few bytes' => ["\xff\xfe", 'binary data, 2 bytes'],
    'a file' => [STDERR, 'binary data'],
    'an enum' => [Status::Active, Status::Active->value],
    'a date' => [new DateTimeImmutable('2026-12-16 11:40:00.5 +01:00'), '2026-12-16T11:40:00.500000+01:00'],
    'an object that is text' => [str('Jan'), 'Jan'],
    'an object that is bytes' => [str("\xff"), 'binary data, 1 byte'],
    'a list' => [['b' => 1, 'a' => [true]], ['b' => 1, 'a' => [true]]],
    'an object' => [(object) ['a' => 1], ['a' => 1]],
    'a list with bytes in it' => [["\xff"], 'a value of type array'],
]);

it('makes a key that text can hold', function (mixed $key, int|string|null $expected) {
    expect(LogValue::key($key))->toBe($expected);
})->with([
    [7, 7], ['7', '7'], ['a-1', 'a-1'], ["\xff\x01", 'ff01'], [Status::Active, Status::Active->value], [str('v-1'), 'v-1'], [null, null], [[1], null],
]);

it('reads a key back as a number or as text', function (mixed $stored, int|string|null $expected) {
    expect(LogValue::storedKey($stored))->toBe($expected);
})->with([['7', 7], [7, 7], ['07', '07'], ['a-1', 'a-1'], ['99999999999999999999', '99999999999999999999'], [null, null]]);
