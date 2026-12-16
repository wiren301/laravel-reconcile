<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Diff;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Eloquent\Conflict;
use IonDonos\Reconcile\Eloquent\MergePreview;
use IonDonos\Reconcile\Eloquent\ModelMerge;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\RecordsMerged;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Exceptions\MergeBlocked;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Log\SpatieChangeLog;
use IonDonos\Reconcile\Log\TableChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AddressData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Data\ListsInfo;
use IonDonos\Reconcile\Tests\Fixtures\Data\OrderInfo;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Member;
use IonDonos\Reconcile\Tests\Fixtures\Models\Parcel;
use IonDonos\Reconcile\Tests\Fixtures\Models\Post;
use IonDonos\Reconcile\Tests\Fixtures\Models\Topic;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;
use IonDonos\Reconcile\Tests\Fixtures\Models\Video;
use IonDonos\Reconcile\Tests\Fixtures\SpatieLogsActivity;
use IonDonos\Reconcile\Tests\Fixtures\Status;
use IonDonos\Reconcile\Tests\TestCase;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Optional;

uses(TestCase::class)->in('Feature');

// The trait moved between version 4 and 5 of spatie/laravel-activitylog.
foreach (['Spatie\Activitylog\Models\Concerns\LogsActivity', 'Spatie\Activitylog\Traits\LogsActivity'] as $trait) {
    if (trait_exists($trait) && ! trait_exists(SpatieLogsActivity::class, false)) {
        class_alias($trait, SpatieLogsActivity::class);
    }
}

function customerShape(): Shape
{
    $text = fn (string $name): Field => new Field($name, FieldType::Text, true);

    return new Shape('Customer', [
        $text('name'),
        $text('email'),
        new Field('address', FieldType::Record, true, shape: new Shape('Address', [$text('line'), $text('city')])),
        new Field('orders', FieldType::RecordList, false, shape: new Shape('Order', [
            new Field('id', FieldType::Integer, false),
            $text('status'),
        ], ['id'])),
        new Field('tags', FieldType::ValueList, false, itemType: FieldType::Text),
        new Field('postcodes', FieldType::RecordList, false, shape: new Shape('Postcode', [
            new Field('country', FieldType::Text, false),
            new Field('zip', FieldType::Text, false),
            $text('note'),
        ], ['country', 'zip'])),
    ]);
}

/**
 * @param  array<string, mixed>  $values
 */
function customer(array $values): Snapshot
{
    return snapshotOf(customerShape(), $values);
}

/**
 * @param  array<string, mixed>  $values
 */
function snapshotOf(Shape $shape, array $values): Snapshot
{
    foreach ($shape->fields as $field) {
        $value = $values[$field->name] ?? null;

        if ($field->type === FieldType::Record && is_array($value)) {
            $values[$field->name] = snapshotOf($field->shape ?? throw new LogicException, $value);
        } elseif ($field->type === FieldType::RecordList) {
            $values[$field->name] = array_map(
                fn (array $item): Snapshot => snapshotOf($field->shape ?? throw new LogicException, $item),
                $value ?? [],
            );
        }
    }

    return new Snapshot($shape, $values);
}

function diff(Snapshot $before, Snapshot $after): ChangeSet
{
    return (new Diff(new Sameness))->between($before, $after);
}

/**
 * @return list<string>
 */
function paths(ChangeSet $changes): array
{
    return array_map(fn (Change $change): string => $change->path(), $changes->all());
}

/**
 * @return array<string, string>
 */
function kinds(ChangeSet $changes): array
{
    $kinds = [];

    foreach ($changes as $change) {
        $kinds[$change->path()] = $change->kind->value;
    }

    return $kinds;
}

/**
 * @param  list<OrderData>  $orders
 * @param  list<string>  $tags
 */
function customerData(
    string $name = 'Jan',
    ?string $email = null,
    ?int $age = null,
    ?AddressData $address = null,
    array $orders = [],
    array $tags = [],
    ?Status $status = null,
    ?DateTimeImmutable $bornOn = null,
): CustomerData {
    return new CustomerData($name, $email, $age, $address, $orders, $tags, $status, $bornOn, []);
}

/**
 * @param  class-string  $class
 * @return list<string>
 */
function fieldNames(string $class): array
{
    return array_map(fn (Field $field): string => $field->name, Reconcile::shape($class)->fields);
}

/**
 * @return array{name: string, slug: string, email: string|null, region: string}
 */
function vendorRow(?string $name = null, ?string $slug = null, ?string $email = null, string $region = 'north'): array
{
    static $counter = 0;
    $counter++;

    return [
        'name' => $name ?? 'Vendor '.$counter,
        'slug' => $slug ?? 'vendor-'.$counter,
        'email' => $email,
        'region' => $region,
    ];
}

/**
 * Two members, where every link to them that a test doesn't name is ignored.
 *
 * @param  array<string, mixed>  $keep
 * @param  array<string, mixed>  $other
 * @return array{Member, Member}
 */
function twoMembers(?Closure $configure = null, array $keep = [], array $other = []): array
{
    Member::$configure = function (Reconciliation $r) use ($configure): void {
        $r->retire(Retire::Mark, 'merged_into_id');
        $configure === null ? null : $configure($r);
    };

    return [Member::create(['name' => 'a', ...$keep]), Member::create(['name' => 'b', ...$other])];
}

/**
 * Two topics, where the other one has post 1 and the videos 1 and 2. The kept one has nothing.
 *
 * @return array{Topic, Topic}
 */
function twoTopics(Closure $configure, Retire $retire = Retire::Mark): array
{
    Topic::$configure = fn (Reconciliation $r) => $configure($r->retire($retire, $retire === Retire::Mark ? 'merged_into_id' : null));
    [$keep, $other] = [Topic::create(['name' => 'a']), Topic::create(['name' => 'b'])];
    $other->posts()->attach(Post::create(['title' => 'x']));
    $other->videos()->attach([Video::create(['title' => 'x'])->id, Video::create(['title' => 'y'])->id]);

    return [$keep, $other];
}

/**
 * What a topic holds, such as "Post 1".
 *
 * @return list<string>
 */
function topicables(Topic $topic): array
{
    return DB::table('topicables')->where('topic_id', $topic->id)->orderBy('topicable_type')->orderBy('topicable_id')->get()
        ->map(fn (stdClass $row): string => class_basename((string) $row->topicable_type).' '.$row->topicable_id)->all();
}

/**
 * Two vendors on a connection whose tables start with px_, and a table that points at them without that prefix.
 *
 * @return array{Vendor, Vendor}
 */
function prefixedVendors(Closure $configure): array
{
    config()->set('database.connections.prefixed', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'px_', 'foreign_key_constraints' => true]);
    $migration = __DIR__.'/database/migrations/2026_12_14_000000_create_fixture_tables.php';
    DB::usingConnection('prefixed', fn () => (require $migration)->up());
    DB::connection('prefixed')->statement('create table vendor_files (id integer primary key, vendor_id integer references px_vendors (id) on delete cascade)');
    Vendor::$configure = $configure;
    $vendor = fn (): Vendor => tap((new Vendor)->setConnection('prefixed')->fill(vendorRow()))->save();

    return [$vendor(), $vendor()];
}

/**
 * Gives a customer three relations over one table: `owned` and `alsoOwned` by its owner_id, `given` by its giver_id.
 * The rows are parcels, or pivot rows that point at a parcel.
 *
 * @return Closure(int|null, int|null, int): void adds row number n for an owner and a giver. In a pivot table that is a row for
 *                                                parcel 1, so that it pairs. Child rows pair by their label, which is always x.
 */
function twoLinks(bool $isPivot, bool $hasStringKeys): Closure
{
    $key = fn (int $n): int|string => $hasStringKeys ? "p-{$n}" : 70 + $n;
    $links = function (Blueprint $table): void {
        $table->unsignedBigInteger('owner_id')->nullable();
        $table->unsignedBigInteger('giver_id')->nullable();
    };
    $code = fn (Blueprint $table, string $name) => $hasStringKeys ? $table->string($name) : $table->integer($name);

    Schema::create('parcels', function (Blueprint $table) use ($links, $code) {
        $code($table, 'code')->primary();
        $table->string('label');
        $links($table);
    });
    Schema::create('customer_parcel', function (Blueprint $table) use ($links, $code) {
        $code($table, 'parcel_code');
        $links($table);
    });

    foreach (['owned' => 'owner_id', 'alsoOwned' => 'owner_id', 'given' => 'giver_id'] as $name => $column) {
        Customer::resolveRelationUsing($name, fn (Customer $customer) => $isPivot
            ? $customer->belongsToMany(Parcel::class, 'customer_parcel', $column, 'parcel_code')
            : $customer->hasMany(Parcel::class, $column));
    }

    return fn (?int $owner, ?int $giver, int $n) => $isPivot
        ? DB::table('customer_parcel')->insert(['parcel_code' => $key(1), 'owner_id' => $owner, 'giver_id' => $giver])
        : DB::table('parcels')->insert(['code' => $key($n), 'label' => 'x', 'owner_id' => $owner, 'giver_id' => $giver]);
}

/**
 * Names two relations of twoLinks() in either order, so that their rows pair.
 *
 * @param  list<string>  $names
 */
function nameLinks(Reconciliation $r, array $names, bool $isPivot, bool $turned): void
{
    foreach ($turned ? array_reverse($names) : $names as $name) {
        $r->relation($name, $isPivot ? null : ['label']);
    }
}

/**
 * The path of the row that twoLinks() pairs.
 */
function linkPath(string $relation, bool $isPivot, bool $hasStringKeys): string
{
    return sprintf('%s[%s]', $relation, $isPivot ? ($hasStringKeys ? 'p-1' : '71') : 'x');
}

/**
 * Each conflict as "kind table(columns) count".
 *
 * @return list<string>
 */
function conflictsIn(MergePreview $preview): array
{
    return array_map(fn (Conflict $conflict): string => sprintf(
        '%s %s(%s) %d', $conflict->kind->value, $conflict->table, implode(',', $conflict->columns), $conflict->count,
    ), $preview->conflicts);
}

/**
 * Every row of every table, to see that a merge that stopped changed nothing.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function everyRow(?string $connection = null): array
{
    $tables = array_column(Schema::connection($connection)->getTables(), 'name');

    return array_combine($tables, array_map(
        fn (string $table): array => array_map(fn (stdClass $row): array => (array) $row, DB::connection($connection)->select("select * from \"{$table}\"")),
        $tables,
    ));
}

/**
 * Shows a lock in the queries. SQLite has none and leaves it out.
 */
function showLocks(): void
{
    DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? '/* for update */' : '';
        }
    });
}

/**
 * The queries of the merge itself, in its transaction.
 *
 * @return list<string>
 */
function queriesInside(ModelMerge $merge): array
{
    $inside = [];
    DB::listen(function (QueryExecuted $query) use (&$inside) {
        if ($query->connection->transactionLevel() > 0) {
            $inside[] = $query->sql;
        }
    });

    try {
        $merge->apply();
    } catch (MergeBlocked) {
        // It read what it needed to see that.
    }

    return $inside;
}

/**
 * @param  class-string<Throwable>  $exception
 */
function expectNothingWritten(ModelMerge $merge, string $exception, string ...$message): void
{
    $before = everyRow();
    Event::listen(RecordsMerged::class, fn () => throw new LogicException('RecordsMerged fired'));

    $thrown = null;

    try {
        $merge->apply();
    } catch (Throwable $e) {
        $thrown = $e;
    }

    Event::forget(RecordsMerged::class);
    expect($thrown)->toBeInstanceOf($exception)->and((string) $thrown?->getMessage())->toContain(...$message === [] ? [''] : $message)
        ->and(everyRow())->toBe($before)->and(DB::transactionLevel())->toBe(0);
}

dataset('rows and keys', [
    'child rows, integer keys' => [false, false],
    'child rows, string keys' => [false, true],
    'pivot rows, integer keys' => [true, false],
    'pivot rows, string keys' => [true, true],
]);

dataset('naming order', ['in this order' => [false], 'turned around' => [true]]);

/**
 * @param  array<string, mixed>  $lists
 */
function lists(array $lists = []): ListsInfo
{
    $info = new ListsInfo(new DataCollection(OrderInfo::class, []), [], new Collection, []);

    foreach ($lists as $name => $list) {
        $info->{$name} = $list;
    }

    return $info;
}

function orderInfo(int $id, string $status): OrderInfo
{
    return new OrderInfo($id, $status, Optional::create());
}

function useOwnTable(): void
{
    (require __DIR__.'/../database/migrations/create_reconcile_changes_table.php.stub')->up();
    config()->set('reconcile.change_log', TableChangeLog::class);
}

/**
 * With the migrations of spatie itself. Version 5 has one, version 4 has three with a class by name.
 */
function useSpatiesLog(): void
{
    foreach (['CreateActivityLogTable', 'AddEventColumnToActivityLogTable', 'AddBatchUuidColumnToActivityLogTable'] as $class) {
        $file = __DIR__.'/../vendor/spatie/laravel-activitylog/database/migrations/'.Str::snake($class).'.php.stub';

        if (class_exists($class, false)) {
            (new $class)->up();
        } elseif (is_file($file)) {
            $migration = require $file;
            ($migration instanceof Migration ? $migration : new $class)->up();
        }
    }

    config()->set('reconcile.change_log', SpatieChangeLog::class);
}

dataset('logs', [
    'our own table' => [useOwnTable(...)],
    'the log of spatie' => [useSpatiesLog(...)],
]);
