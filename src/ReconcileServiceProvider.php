<?php

namespace IonDonos\Reconcile;

use Illuminate\Foundation\Application;
use IonDonos\Reconcile\Core\PickPolicy;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\TypeDefaults;
use IonDonos\Reconcile\Describers\ClassDescriber;
use IonDonos\Reconcile\Describers\Describer;
use IonDonos\Reconcile\Describers\DescriberRegistry;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\SchemaCache;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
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

    public function packageRegistered(): void
    {
        $this->app->scoped(Sameness::class, function (): Sameness {
            /** @var array<string, bool> $defaults */
            $defaults = config('reconcile.type_defaults', []);

            return new Sameness(TypeDefaults::fromArray($defaults));
        });

        $this->app->scoped(SchemaCache::class);
        $this->app->scoped(ModelDescriber::class);

        $this->app->scoped(Reconciler::class, function (Application $app): Reconciler {
            /** @var list<string> $configured */
            $configured = config('reconcile.describers', []);
            /** @var string $policy */
            $policy = config('reconcile.default_pick');
            $sameness = $app->make(Sameness::class);

            $describers = [];

            foreach ($configured as $class) {
                $describer = $app->make($class);
                $describers[] = $describer instanceof Describer ? $describer : throw InvalidConfiguration::notA('describers', $class, 'Describer');
            }

            $pick = $app->make($policy);

            return new Reconciler(
                new DescriberRegistry([...$describers, $app->make(ModelDescriber::class), new ClassDescriber($sameness)]),
                $sameness,
                $pick instanceof PickPolicy ? $pick : throw InvalidConfiguration::notA('default_pick', $policy, 'PickPolicy'),
            );
        });
    }
}
