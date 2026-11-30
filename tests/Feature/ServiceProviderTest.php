<?php

use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use IonDonos\Reconcile\Facades\Reconcile;

it('merges the package config', function () {
    expect(config('reconcile.describers'))->toBe([])
        ->and(config('reconcile.type_defaults.text'))->toBeTrue();
});

it('refuses a default pick that is not a policy', function () {
    config()->set('reconcile.default_pick', stdClass::class);
    expect(fn () => Reconcile::merge(customerData(), customerData()))->toThrow(InvalidConfiguration::class, 'default_pick');
});
