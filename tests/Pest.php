<?php

use Illuminate\Support\Facades\DB;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Diff;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AddressData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Models\Member;
use IonDonos\Reconcile\Tests\Fixtures\Models\Post;
use IonDonos\Reconcile\Tests\Fixtures\Models\Topic;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;
use IonDonos\Reconcile\Tests\Fixtures\Models\Video;
use IonDonos\Reconcile\Tests\Fixtures\Status;
use IonDonos\Reconcile\Tests\TestCase;

uses(TestCase::class)->in('Feature');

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
