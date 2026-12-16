<?php

namespace IonDonos\Reconcile\Tests;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Application;
use IonDonos\Reconcile\ReconcileServiceProvider;
use IonDonos\Reconcile\Tests\Fixtures\ArrayChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Models\Account;
use IonDonos\Reconcile\Tests\Fixtures\Models\CastAddress;
use IonDonos\Reconcile\Tests\Fixtures\Models\CastTag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Member;
use IonDonos\Reconcile\Tests\Fixtures\Models\Topic;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\LaravelData\LaravelDataServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function tearDown(): void
    {
        Customer::$configure = null;
        Vendor::$configure = null;
        Account::$configure = null;
        Member::$configure = null;
        Topic::$configure = null;
        CastAddress::$cityCast = null;
        CastTag::$roleCast = null;
        ArrayChangeLog::$entries = [];
        Relation::morphMap([], false);
        Relation::requireMorphMap(false);

        parent::tearDown();
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return array_values(array_filter([LaravelDataServiceProvider::class, ActivitylogServiceProvider::class, ReconcileServiceProvider::class], class_exists(...)));
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    }

    protected function defineDatabaseMigrations(): void
    {
        if (is_dir(__DIR__.'/database/migrations')) {
            $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        }
    }
}
