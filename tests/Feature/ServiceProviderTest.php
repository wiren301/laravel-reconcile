<?php

it('merges the package config', function () {
    expect(config('reconcile.describers'))->toBe([])
        ->and(config('reconcile.type_defaults.text'))->toBeTrue();
});
