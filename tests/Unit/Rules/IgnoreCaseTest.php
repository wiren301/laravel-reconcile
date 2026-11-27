<?php

use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Rules\IgnoreCase;

it('ignores case', function () {
    expect((new Sameness)->same(new Field('email', FieldType::Text, true, [new IgnoreCase]), 'Jan@X.nl ', 'jan@x.nl', 'Customer', 'email'))->toBeTrue();
});

it('leaves other values unchanged', function () {
    expect((new IgnoreCase)->normalize(5))->toBe(5);
});
