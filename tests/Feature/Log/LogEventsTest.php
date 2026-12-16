<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

class ScoreEvent
{
    public function __construct(public LoggedScore $row) {}
}

class ScoreWithEvents extends LoggedScore
{
    protected $dispatchesEvents = ['created' => ScoreEvent::class, 'updated' => ScoreEvent::class];
}

class ScoreWithOwnMethod extends Model
{
    use LogsChanges;

    protected $table = 'scores';

    protected $guarded = [];

    protected function fireModelEvent($event, $halt = true): mixed
    {
        return parent::fireModelEvent($event, $halt);
    }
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
        $table->string('number')->nullable()->unique();
        $table->dateTime('seen_at')->nullable();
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
    'increment after a save without events' => [function (LoggedScore $row) {
        $row->name = 'a';
        $row->fill(['number' => 'x'])->saveQuietly();
        $row->name = 'not saved';
        $row->increment('score');
    }, 6],
]);

it('logs a save by a listener once, with the values from just before it', function (Closure $listen, array $expected) {
    $listen();
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    $row->wasRecentlyCreated = false;
    $row->update(['name' => 'b']);
    expect($row->history()->reverse()->values()->map(fn (LogEntry $entry): array => [$entry->event->value, $entry->old, $entry->new])->all())->toBe($expected);
})->with([
    'a created listener that sets a number' => [
        fn () => LoggedScore::created(fn (LoggedScore $row) => $row->update(['number' => 'INV-'.$row->id])),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['number' => null], ['number' => 'INV-1']], ['updated', ['name' => 'a'], ['name' => 'b']]],
    ],
    'a created listener that saves nothing new' => [
        fn () => LoggedScore::created(fn (LoggedScore $row) => $row->save()),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a'], ['name' => 'b']]],
    ],
    'an updated listener' => [
        fn () => LoggedScore::updated(fn (LoggedScore $row) => $row->score === 1 ? $row->update(['score' => 2]) : null),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a'], ['name' => 'b']], ['updated', ['score' => 1], ['score' => 2]]],
    ],
    'a saved listener' => [
        fn () => LoggedScore::saved(fn (LoggedScore $row) => $row->name === 'b' && $row->score === 1 ? $row->update(['score' => 2]) : null),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a'], ['name' => 'b']], ['updated', ['score' => 1], ['score' => 2]]],
    ],
    'an updated listener that counts' => [
        fn () => LoggedScore::updated(fn (LoggedScore $row) => $row->score === 1 ? $row->fill(['number' => 'not saved'])->increment('score') : null),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a'], ['name' => 'b']], ['updated', ['score' => 1], ['score' => 2]]],
    ],
    'a listener that counts and one that saves' => [
        function () {
            LoggedScore::updated(fn (LoggedScore $row) => $row->score === 1 ? $row->increment('score') : null);
            LoggedScore::updated(fn (LoggedScore $row) => $row->number === null ? $row->update(['number' => 'x']) : null);
        },
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a'], ['name' => 'b']], ['updated', ['score' => 1], ['score' => 2]], ['updated', [], ['number' => 'x']]],
    ],
    'an updated listener that deletes' => [
        fn () => LoggedScore::updated(fn (LoggedScore $row) => $row->delete()),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a'], ['name' => 'b']], ['deleted', ['name' => 'b', 'score' => 1], []]],
    ],
    'an updating listener' => [
        fn () => LoggedScore::updating(fn (LoggedScore $row) => $row->score === 1 ? $row->fill(['score' => 2])->save() : null),
        [['created', [], ['name' => 'a', 'score' => 1]], ['updated', ['name' => 'a', 'score' => 1], ['name' => 'b', 'score' => 2]]],
    ],
]);

it('logs before the listeners of an event class run, also when one of them returns something', function () {
    Event::listen(ScoreEvent::class, function (ScoreEvent $event): bool {
        return $event->row->score === 1 && $event->row->increment('score') > 0;
    });
    $row = ScoreWithEvents::create(['name' => 'a', 'score' => 1]);
    $row->update(['name' => 'b']);
    expect($row->history()->reverse()->values()->map(fn (LogEntry $entry): array => [$entry->event->value, $entry->old, $entry->new])->all())->toBe([
        ['created', [], ['name' => 'a', 'score' => 1]],
        ['updated', ['score' => 1], ['score' => 2]],
        ['updated', ['name' => 'a'], ['name' => 'b']],
    ]);
});

it('logs nothing that is saved without events', function (Closure $save) {
    $row = LoggedScore::create(['name' => 'a']);
    $save($row);
    expect($row->history())->toHaveCount(1);
})->with([
    'saveQuietly()' => [fn (LoggedScore $row) => $row->fill(['name' => 'b'])->saveQuietly()],
    'withoutEvents()' => [fn (LoggedScore $row) => LoggedScore::withoutEvents(fn () => $row->update(['name' => 'b']))],
]);

it('refuses a model with an event method of its own, because nothing would be logged', function () {
    expect(fn () => ScoreWithOwnMethod::create(['name' => 'a']))->toThrow(InvalidConfiguration::class, 'fireModelEvent')
        ->and(LoggedScore::query()->count())->toBe(0);
});

it('knows the old value of a count that was not loaded', function () {
    $id = LoggedScore::create(['name' => 'a', 'score' => 5])->id;
    $part = LoggedScore::query()->select('id')->findOrFail($id);
    $part->increment('score');
    expect($part->history()->first()?->changes())->toBe([['path' => 'score', 'kind' => 'changed', 'old' => 5, 'new' => 6]]);
});

it('logs the extra columns of increment() once', function () {
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    $row->increment('score', 1, ['name' => 'b']);
    $row->increment('score');
    expect($row->history()->map(fn (LogEntry $entry): array => $entry->new)->all())->toBe([['score' => 3], ['name' => 'b', 'score' => 2], ['name' => 'a', 'score' => 1]]);
});

it('knows the old value after a raw expression', function () {
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    $row->update(['score' => DB::raw('score + 1')]);
    $row->update(['score' => 5]);
    expect($row->history()->first()?->old)->toBe(['score' => 2]);

    $row->update(['score' => DB::raw('score + 1')]);
    $row->delete();
    expect($row->history()->first()?->old)->toBe(['name' => 'a', 'score' => 6]);
});

it('goes by the record as it was loaded last, also after a save that failed', function () {
    LoggedScore::create(['name' => 'x', 'number' => 'taken']);
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    $row->update(['score' => DB::raw('score + 1')]);
    expect(fn () => $row->update(['number' => 'taken']))->toThrow(UniqueConstraintViolationException::class);
    DB::table('scores')->where('id', $row->id)->update(['score' => 10]);
    $row->refresh()->update(['score' => 11]);
    expect($row->history()->first()?->old)->toBe(['score' => 10]);
});

it('saves a record that is gone the way Eloquent does, without an old value it cannot know', function () {
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    $row->update(['score' => DB::raw('score + 1')]);
    DB::table('scores')->delete();
    expect($row->update(['score' => 5]))->toBeTrue()
        ->and($row->history()->first()?->changes())->toBe([['path' => 'score', 'kind' => 'changed', 'new' => 5]]);
});

it('looks at the table that the record is in', function () {
    config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
    Schema::connection('second')->create('old_scores', function (Blueprint $table) {
        $table->id();
        $table->string('extra');
    });
    $row = (new LoggedScore)->setConnection('second')->setTable('old_scores');
    $row->fill(['extra' => 'x'])->save();
    expect($row->history()->first()?->new)->toBe(['extra' => 'x']);
});

it('does not log a change whose save failed', function (Closure $fail) {
    LoggedScore::create(['name' => 'x', 'number' => 'taken']);
    $row = LoggedScore::create(['name' => 'a', 'score' => 1, 'number' => 'own']);
    $row->number = 'taken';
    $fail($row);
    $row->increment('score');
    expect($row->history()->first()?->old)->toBe(['score' => 1])
        ->and($row->history()->first()?->new)->toBe(['score' => 2]);
})->with([
    'the database refuses it' => [function (LoggedScore $row): void {
        expect(fn () => $row->save())->toThrow(UniqueConstraintViolationException::class);
    }],
    'a listener cancels the save' => [function (LoggedScore $row): void {
        $isCancelled = true;
        LoggedScore::saving(function () use (&$isCancelled): ?bool {
            return $isCancelled ? false : null;
        });
        expect($row->save())->toBeFalse();
        $isCancelled = false;
    }],
    'a listener cancels the update' => [function (LoggedScore $row): void {
        $isCancelled = true;
        LoggedScore::updating(function () use (&$isCancelled): ?bool {
            return $isCancelled ? false : null;
        });
        expect($row->save())->toBeFalse();
        $isCancelled = false;
    }],
]);

it('logs a date without a cast as it is stored', function () {
    $row = LoggedScore::create(['name' => 'a', 'seen_at' => new DateTimeImmutable('2026-12-16 11:40:00.123456')]);
    expect($row->history()->first()?->new)->toBe(['name' => 'a', 'seen_at' => '2026-12-16 11:40:00']);

    $row->update(['seen_at' => new DateTimeImmutable('2026-12-17 11:40:00.5')]);
    expect($row->history()->first()?->changes())->toBe([['path' => 'seen_at', 'kind' => 'changed', 'old' => '2026-12-16 11:40:00', 'new' => '2026-12-17 11:40:00']]);
});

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
    LoggedScore::create(['name' => 'a']);
    DB::enableQueryLog();
    $row = LoggedScore::create(['name' => 'a', 'score' => 1]);
    $row->update(['name' => 'b', 'score' => 2]);
    $row->update(['name' => 'a']);
    $row->delete();
    expect(DB::getQueryLog())->toHaveCount(4);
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

it('leaves the timestamps out, also when the first record of the request was saved without them', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    app()->forgetScopedInstances();
    $customer->timestamps = false;
    $customer->update(['name' => 'Piet']);
    $other = LoggedCustomer::create(['name' => 'Klaas']);
    expect($other->history()->first()?->new)->toBe(['name' => 'Klaas'])
        ->and(Reconcile::merge($customer, $other)->preview()->fieldChoices)->toBe(['name' => 'keep']);
});

it('leaves the timestamps out when the first save was in withoutTimestamps()', function () {
    LoggedCustomer::withoutTimestamps(fn () => LoggedCustomer::create(['name' => 'Jan']));
    expect(LoggedCustomer::create(['name' => 'Klaas'])->history()->first()?->new)->toBe(['name' => 'Klaas']);
});

it('keeps plain text out that was stored before the column was encrypted', function () {
    $id = DB::table('customers')->insertGetId(['name' => 'Jan', 'private_note' => 'plain-one']);
    LoggedCustomer::findOrFail($id)->delete();
    expect(LoggedCustomer::withTrashed()->findOrFail($id)->history()->first()?->old)->toBe(['name' => 'Jan', 'vip' => false, 'private_note' => 'a value that cannot be decrypted'])
        ->and(serialize(ArrayChangeLog::$entries))->not->toContain('plain-');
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
