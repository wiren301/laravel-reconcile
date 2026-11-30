<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Eloquent\SchemaCache;

/**
 * @return list<string>
 */
function linksTo(string $table, string $connection = 'testing'): array
{
    return array_map(
        fn (array $link): string => sprintf('%s(%s) to %s, %s', $link['table'], implode(',', $link['columns']), implode(',', $link['foreign_columns']), $link['on_delete']),
        app(SchemaCache::class)->referencing($connection, $table),
    );
}

it('finds every foreign key that points at a table', function () {
    expect(linksTo('vendors'))->toBe([
        'vendor_contacts(vendor_id) to id, cascade',
        'vendor_files(vendor_id) to id, restrict',
        'vendor_notes(vendor_id) to id, set null',
    ]);
});

it('tells tables with the same name in two schemas apart', function () {
    DB::statement("attach ':memory:' as archive");
    DB::statement('create table archive.vendors (id integer primary key)');
    DB::statement('create table archive.vendor_files (id integer primary key, old_vendor_id integer references vendors (id) on delete cascade)');
    DB::statement('create table archive.receipts (id integer primary key, vendor_id integer references vendors (id))');

    expect(linksTo('vendors'))->toBe([
        'vendor_contacts(vendor_id) to id, cascade',
        'vendor_files(vendor_id) to id, restrict',
        'vendor_notes(vendor_id) to id, set null',
    ])
        ->and(linksTo('main.vendors'))->toBe(linksTo('vendors'))
        ->and(linksTo('archive.vendors'))->toBe([
            'archive.receipts(vendor_id) to id, no action',
            'archive.vendor_files(old_vendor_id) to id, cascade',
        ]);
});

it('finds links on a connection with a table prefix', function () {
    config()->set('database.connections.prefixed', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'px_']);
    Schema::connection('prefixed')->create('vendors', fn (Blueprint $table) => $table->id());
    Schema::connection('prefixed')->create('vendor_files', function (Blueprint $table) {
        $table->id();
        $table->foreignId('vendor_id')->constrained();
    });

    // Without the prefix this table can't be reached; cutting its name off would give the one above a second time.
    DB::connection('prefixed')->statement('create table xy_vendor_files (id integer primary key)');

    expect(linksTo('vendors', 'prefixed'))->toBe(['vendor_files(vendor_id) to id, no action']);
});

it('passes over a table whose name has a dot in it', function () {
    DB::statement('create table "old.vendor.files" (id integer primary key, vendor_id integer references vendors (id))');

    expect(linksTo('vendors'))->toHaveCount(3);
});

it('finds a link that names the table in another case', function () {
    DB::statement('create table vendor_logs (id integer primary key, vendor_id integer references Vendors (id))');

    expect(linksTo('vendors'))->toContain('vendor_logs(vendor_id) to id, no action');
});

it('tells whether two names are the same table', function () {
    $schema = app(SchemaCache::class);
    expect($schema->isSameTable('testing', 'vendors', 'main.vendors'))->toBeTrue()
        ->and($schema->isSameTable('testing', 'vendors', 'Vendors'))->toBeTrue()
        ->and($schema->isSameTable('testing', 'vendors', 'archive.vendors'))->toBeFalse()
        ->and($schema->isSameTable('testing', 'vendors', 'vendor_files'))->toBeFalse();
});
