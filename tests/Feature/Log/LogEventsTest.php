<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Eloquent\LogsChanges;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Tests\Fixtures\ArrayChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Status;

class LoggedScore extends Model
{
    use LogsChanges;

    public $timestamps = false;

    protected $table = 'scores';

    protected $guarded = [];
}

class LoggedVoucher extends Model
{
    use LogsChanges;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'vouchers';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected $guarded = [];
}

beforeEach(function () {
    config()->set('reconcile.change_log', ArrayChangeLog::class);
    Schema::create('scores', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->integer('score')->default(0);
    });
});

/**
 * @return list<array{string, list<array<string, mixed>>}>
 */
function entriesOf(LoggedCustomer|LoggedScore $record): array
{
    return $record->history()->map(fn (LogEntry $entry): array => [$entry->event->value, $entry->changes()])->all();
}

it('logs creating, deleting and restoring', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'phone' => '', 'email' => null]);
    $customer->name = 'not saved';
    $customer->delete();
    $customer->restore();

    expect(entriesOf($customer))->toBe([
        ['restored', []],
        // restore() saves the model, and the open change with it.
        ['updated', [['path' => 'name', 'kind' => 'changed', 'old' => 'Jan', 'new' => 'not saved']]],
        ['deleted', [['path' => 'name', 'kind' => 'removed', 'old' => 'Jan', 'new' => null]]],
        ['created', [['path' => 'name', 'kind' => 'added', 'old' => null, 'new' => 'Jan']]],
    ]);
});

it('logs a plain restore as one entry', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    $customer->delete();
    $customer->restore();
    expect(array_column(entriesOf($customer), 0))->toBe(['restored', 'deleted', 'created']);
});

it('logs one entry for a delete for good', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'vip' => false]);
    $customer->forceDelete();
    expect(array_column(entriesOf($customer), 0))->toBe(['deleted', 'created'])
        ->and($customer->history()->first()?->old)->toBe(['name' => 'Jan', 'vip' => false]);
});

it('keeps hidden and encrypted values out of a created and a deleted entry', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'secret' => 'plain-one', 'private_note' => 'plain-two']);
    $customer->delete();
    $stored = ['name' => 'Jan', 'private_note' => $customer->getAttributes()['private_note']];
    expect($customer->history()->last()?->new)->toBe($stored)
        ->and($customer->history()->first()?->old)->toBe($stored)
        ->and(serialize(ArrayChangeLog::$entries))->not->toContain('plain-');
});

it('leaves the old value out when it was not loaded', function (?string $new) {
    $id = LoggedCustomer::create(['name' => 'Jan', 'phone' => '06 1'])->id;
    $part = LoggedCustomer::query()->select('id')->findOrFail($id);
    $part->update(['phone' => $new]);
    expect($part->history()->first()?->changes())->toBe([['path' => 'phone', 'kind' => 'changed', 'new' => $new]]);
})->with(['06 2', null]);

it('logs only what increment() saved', function (Closure $count, int $score) {
    $row = LoggedScore::create(['name' => 'a', 'score' => 5]);
    $row->name = 'not saved';
    $count($row);
    expect(entriesOf($row)[0])->toBe(['updated', [['path' => 'score', 'kind' => 'changed', 'old' => 5, 'new' => $score]]])
        ->and(entriesOf($row))->toHaveCount(2);

    $row->save();
    expect(entriesOf($row)[0])->toBe(['updated', [['path' => 'name', 'kind' => 'changed', 'old' => 'a', 'new' => 'not saved']]]);
})->with([
    'increment' => [fn (LoggedScore $row) => $row->increment('score'), 6],
    'decrement' => [fn (LoggedScore $row) => $row->decrement('score', 2), 3],
    'increment after a save without changes' => [function (LoggedScore $row) {
        $row->name = 'a';
        $row->save();
        $row->name = 'not saved';
        $row->increment('score');
    }, 6],
]);

it('logs what is stored after increment(), also when someone else counted too', function () {
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    DB::table('scores')->update(['score' => 10]);
    $row->increment('score');
    expect($row->history()->first()?->new)->toBe(['score' => 11]);
});

it('logs nothing when increment() found no record', function () {
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    DB::table('scores')->delete();
    $row->increment('score');
    expect(entriesOf($row))->toHaveCount(1);
});

it('reads the result of a raw expression back', function () {
    $row = LoggedScore::create(['name' => DB::raw("'a' || 'b'"), 'score' => 1]);
    expect($row->history()->first()?->new)->toBe(['name' => 'ab', 'score' => 1]);

    $row->refresh()->update(['score' => DB::raw('score + 1'), 'name' => 'c']);
    expect($row->history()->first()?->changes())->toBe([
        ['path' => 'name', 'kind' => 'changed', 'old' => 'ab', 'new' => 'c'],
        ['path' => 'score', 'kind' => 'changed', 'old' => 1, 'new' => 2],
    ]);
});

it('does not read anything back for an ordinary save', function () {
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    DB::enableQueryLog();
    $row->update(['name' => 'b', 'score' => 2]);
    expect(DB::getQueryLog())->toHaveCount(1);
});

it('saves a value it cannot read or show', function () {
    $id = DB::table('customers')->insertGetId(['name' => 'Jan', 'status' => 'gone', 'phone' => "\xff\xfe"]);
    $customer = LoggedCustomer::findOrFail($id);
    $customer->update(['status' => Status::Active, 'phone' => '06 1']);

    expect($customer->fresh()?->status)->toBe(Status::Active)
        ->and($customer->history()->first()?->old)->toBe(['phone' => 'binary data, 2 bytes', 'status' => 'gone'])
        ->and($customer->history()->first()?->new)->toBe(['phone' => '06 1', 'status' => 'active']);
});

it('creates and deletes a record with a value it cannot read or show', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'phone' => "\xff"]);
    $customer->delete();
    expect($customer->history()->last()?->new)->toBe(['name' => 'Jan', 'phone' => 'binary data, 1 byte'])
        ->and($customer->history()->first()?->old)->toBe(['name' => 'Jan', 'phone' => 'binary data, 1 byte']);
});

it('keeps a hidden field out after makeVisible()', function () {
    $customer = (new LoggedCustomer(['name' => 'Jan', 'secret' => 'x']))->makeVisible('secret');
    $customer->save();
    expect($customer->history()->first()?->new)->toBe(['name' => 'Jan']);
});

it('keeps a hidden field out of a difference after makeVisible()', function () {
    [$a, $b] = [LoggedCustomer::create(['name' => 'Jan', 'secret' => 'x']), LoggedCustomer::create(['name' => 'Jan', 'secret' => 'y'])];
    app()->forgetScopedInstances();
    expect(paths(Reconcile::diff($a->makeVisible('secret'), $b)))->toBe([]);
});

it('says so when the database made a key that the model does not know', function () {
    Schema::create('vouchers', function (Blueprint $table) {
        $table->string('code')->default('made-by-the-database')->primary();
        $table->string('name');
    });
    expect(fn () => LoggedVoucher::create(['name' => 'x']))->toThrow(InvalidConfiguration::class, 'code');
});

it('keeps records with binary keys apart, and users too', function () {
    useOwnTable();
    Schema::create('vouchers', function (Blueprint $table) {
        $table->binary('code')->primary();
        $table->string('name');
    });
    $this->actingAs(new GenericUser(['id' => "\xff\x01"]));
    [$one, $two] = [LoggedVoucher::create(['code' => "\xff\x01", 'name' => 'one']), LoggedVoucher::create(['code' => "\xff\x02", 'name' => 'two'])];
    expect($one->history()->map(fn (LogEntry $entry): mixed => $entry->new['name'])->all())->toBe(['one'])
        ->and($two->history()->map(fn (LogEntry $entry): mixed => $entry->new['name'])->all())->toBe(['two'])
        ->and($one->history()->first()?->by)->toBe(['type' => GenericUser::class, 'id' => 'ff01']);
});

it('finds the history of a record whose key was an object when it was made', function () {
    useOwnTable();
    Schema::create('vouchers', function (Blueprint $table) {
        $table->string('code')->primary();
        $table->string('name');
    });
    LoggedVoucher::create(['code' => str('v-1'), 'name' => 'x']);
    expect(LoggedVoucher::findOrFail('v-1')->history())->toHaveCount(1);
});
