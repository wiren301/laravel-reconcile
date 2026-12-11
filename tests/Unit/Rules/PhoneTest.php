<?php

use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Rules\Phone;

it('compares phone numbers in E.164 for a region', function (string $a, string $b, bool $same) {
    expect((new Sameness)->same(new Field('phone', FieldType::Text, true, [new Phone('NL')]), $a, $b, 'Customer', 'phone'))->toBe($same);
})->with([
    ['06 12 34 56 78', '+31612345678', true],
    ['0031 6 12345678', '06-12345678', true],
    ['0032 470 12 34 56', '+32 470 12 34 56', true],
    ['+32 470 12 34 56', '0470123456', false],
    'an extension' => ['020 123 4567 ext. 12', '020 123 4567', false],
    'two extensions' => ['020 123 4567 ext. 12', '020 123 4567 ext. 13', false],
    'one extension written two ways' => ['020-1234567 x12', '+31 20 123 45 67;ext=12', true],
    ['n.v.t.', 'n.v.t.', true],
    ['n.v.t.', '0612345678', false],
]);

it('leaves non-strings unchanged', function () {
    expect((new Phone('NL'))->normalize(612345678))->toBe(612345678);
});
