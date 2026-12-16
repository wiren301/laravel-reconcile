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
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\ChangeRecorder;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class ReconcileServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-reconcile')
            ->hasConfigFile('reconcile')
            ->hasMigration('create_reconcile_changes_table');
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

        $this->app->scoped(ChangeRecorder::class);

        $this->app->scoped(ChangeLog::class, function (Application $app): ChangeLog {
            /** @var string $configured */
            $configured = config('reconcile.change_log');
            $log = $app->make($configured);

            return $log instanceof ChangeLog ? $log : throw InvalidConfiguration::notA('change_log', $configured, 'ChangeLog');
        });

        $this->app->scoped(PickPolicy::class, function (Application $app): PickPolicy {
            /** @var string $configured */
            $configured = config('reconcile.default_pick');
            $policy = $app->make($configured);

            return $policy instanceof PickPolicy ? $policy : throw InvalidConfiguration::notA('default_pick', $configured, 'PickPolicy');
        });

        $this->app->scoped(Reconciler::class, function (Application $app): Reconciler {
            /** @var list<string> $configured */
            $configured = config('reconcile.describers', []);
            $sameness = $app->make(Sameness::class);

            $describers = [];

            foreach ($configured as $class) {
                $describer = $app->make($class);
                $describers[] = $describer instanceof Describer ? $describer : throw InvalidConfiguration::notA('describers', $class, 'Describer');
            }

            return new Reconciler(
                new DescriberRegistry([...$describers, $app->make(ModelDescriber::class), new ClassDescriber($sameness)]),
                $sameness,
                $app->make(PickPolicy::class),
            );
        });
    }
}
