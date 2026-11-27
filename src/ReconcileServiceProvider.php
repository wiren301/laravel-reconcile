<?php

namespace IonDonos\Reconcile;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class ReconcileServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-reconcile')
            ->hasConfigFile('reconcile');
    }
}
