<?php

use Illuminate\Database\Query\Processors\SQLiteProcessor;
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

it('finds links on a connection with a table prefix, and gives a table without it its full name in quotes', function () {
    config()->set('database.connections.prefixed', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'px_']);
    Schema::connection('prefixed')->create('vendors', fn (Blueprint $table) => $table->id());
    Schema::connection('prefixed')->create('vendor_files', function (Blueprint $table) {
        $table->id();
        $table->foreignId('vendor_id')->constrained();
    });
    DB::connection('prefixed')->statement('create table vendor_files (id integer primary key, old_vendor_id integer references px_vendors (id) on delete cascade)');
    // Another table than the model's, whose name only lacks the prefix.
    DB::connection('prefixed')->statement('create table vendors (id integer primary key)');
    DB::connection('prefixed')->statement('create table receipts (id integer primary key, vendor_id integer references vendors (id))');

    expect(linksTo('vendors', 'prefixed'))->toBe([
        'vendor_files(vendor_id) to id, no action',
        '"vendor_files"(old_vendor_id) to id, cascade',
    ]);
});

it('finds links from a table whose name Laravel would take apart', function (string $name) {
    DB::statement(sprintf('create table "%s" (id integer primary key, vendor_id integer references vendors (id))', $name));
    DB::statement("attach ':memory:' as archive");
    DB::statement('create table archive.vendors (id integer primary key)');
    DB::statement(sprintf('create table archive."%s" (id integer primary key, vendor_id integer references vendors (id))', $name));

    expect(linksTo('vendors'))->toContain(sprintf('"%s"(vendor_id) to id, no action', $name))->toHaveCount(4)
        ->and(linksTo('archive.vendors'))->toBe([sprintf('archive."%s"(vendor_id) to id, no action', $name)]);
})->with(['old.files', 'old.vendor.files', 'files as sent']);

it('reads past a schema with a dot in its name', function () {
    DB::statement("attach ':memory:' as \"old.archive\"");
    DB::statement('create table "old.archive".vendors (id integer primary key)');
    DB::statement('create table "old.archive".receipts (id integer primary key, vendor_id integer references vendors (id))');

    expect(linksTo('vendors'))->toHaveCount(3)
        ->and(linksTo('old.archive."vendors"'))->toBe(['old.archive."receipts"(vendor_id) to id, no action']);
});

it('gives the rows of a table by the name its link has', function (string $name) {
    DB::statement("attach ':memory:' as archive");
    DB::statement('create table vendor_logs (id integer primary key)');
    DB::statement('create table "old.files" (id integer primary key)');
    DB::statement('create table archive."old.files" (id integer primary key)');
    DB::statement(['vendor_logs' => 'insert into vendor_logs values (7)', '"old.files"' => 'insert into "old.files" values (7)', 'archive."old.files"' => 'insert into archive."old.files" values (7)'][$name]);

    expect(app(SchemaCache::class)->rows('testing', $name)->pluck('id')->all())->toBe([7]);
})->with(['vendor_logs', '"old.files"', 'archive."old.files"']);

it('finds a link that names the table in another case', function () {
    DB::statement('create table vendor_logs (id integer primary key, vendor_id integer references Vendors (id))');

    expect(linksTo('vendors'))->toContain('vendor_logs(vendor_id) to id, no action');
});

it('gives the columns of a foreign key as the tables spell them, however the key does', function (string $child, string $sql) {
    Schema::table('vendors', fn (Blueprint $table) => $table->string('Vat_Number')->nullable()->unique());
    DB::statement($sql);

    expect(linksTo('vendors'))->toContain($child);
})->with([
    'the primary key' => ['vendor_logs(vendor_id) to id, cascade', 'create table vendor_logs (id integer primary key, vendor_id integer references vendors (ID) on delete cascade)'],
    'another column' => ['vendor_logs(vat) to Vat_Number, no action', 'create table vendor_logs (id integer primary key, vat varchar references vendors (vat_number))'],
    'several columns' => ['vendor_logs(Mail,Area) to email,region, no action', 'create table vendor_logs (id integer primary key, Mail varchar, Area varchar, foreign key (mail, AREA) references vendors (EMAIL, Region))'],
    'a table Laravel cannot name' => ['"old.logs"(Vendor_Id) to id, no action', 'create table "old.logs" (id integer primary key, Vendor_Id integer references vendors (Id))'],
]);

it('matches the columns of the table that holds the key too, for a database that spells those another way', function (string $table) {
    DB::statement('create table "old.logs" (id integer primary key, Vendor_Id integer references vendors (id))');
    DB::connection()->setPostProcessor(new class extends SQLiteProcessor
    {
        public function processForeignKeys($results): array
        {
            return array_map(fn (array $key): array => [...$key, 'columns' => array_map(strtoupper(...), $key['columns'])], parent::processForeignKeys($results));
        }
    });

    expect(linksTo('vendors'))->toContain($table);
})->with(['vendor_files(vendor_id) to id, restrict', '"old.logs"(Vendor_Id) to id, no action']);

it('keeps the exact name on a database where two columns can differ by case alone', function (string $column) {
    DB::statement("create table vendor_logs (id integer primary key, vendor_id integer references vendors ({$column}))");
    DB::connection()->setPostProcessor(new class extends SQLiteProcessor
    {
        public function processColumns($results, $sql = ''): array
        {
            $columns = parent::processColumns($results, $sql);

            return [...$columns, ...array_map(fn (array $column): array => [...$column, 'name' => strtoupper($column['name'])], $columns)];
        }
    });

    expect(linksTo('vendors'))->toContain("vendor_logs(vendor_id) to {$column}, no action");
})->with(['id', 'ID']);

it('tells whether two names are the same table', function () {
    $schema = app(SchemaCache::class);
    expect($schema->isSameTable('testing', 'vendors', 'main.vendors'))->toBeTrue()
        ->and($schema->isSameTable('testing', 'vendors', 'Vendors'))->toBeTrue()
        ->and($schema->isSameTable('testing', 'vendors', 'archive.vendors'))->toBeFalse()
        ->and($schema->isSameTable('testing', 'vendors', 'vendor_files'))->toBeFalse()
        ->and($schema->isSameTable('testing', '"old.files"', 'main."Old.Files"'))->toBeTrue()
        ->and($schema->isSameTable('testing', '"old.files"', 'old.files'))->toBeFalse();
});

it('tells a table with the prefix from one without it', function () {
    config()->set('database.connections.prefixed', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'px_']);
    $schema = app(SchemaCache::class);
    expect($schema->isSameTable('prefixed', 'vendors', '"px_vendors"'))->toBeTrue()
        ->and($schema->isSameTable('prefixed', 'main.vendors', '"px_vendors"'))->toBeTrue()
        ->and($schema->isSameTable('prefixed', 'vendors', '"vendors"'))->toBeFalse();
});
