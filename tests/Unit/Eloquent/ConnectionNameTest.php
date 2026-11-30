<?php

use IonDonos\Reconcile\Eloquent\ConnectionName;

it('takes off only the suffix that Laravel adds', function (string $name, string $expected) {
    expect(ConnectionName::withoutSuffix($name))->toBe($expected);
})->with([
    'none' => ['tenant', 'tenant'],
    'read' => ['tenant::read', 'tenant'],
    'write' => ['tenant::write', 'tenant'],
    'direct' => ['tenant::direct', 'tenant'],
    'a name that starts like one' => ['tenant::readonly', 'tenant::readonly'],
    'a name that ends like one' => ['tenant-read', 'tenant-read'],
]);
