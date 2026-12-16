<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Log\LogEvent;
use IonDonos\Reconcile\Log\SpatieChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedCustomer;
use Spatie\Activitylog\Models\Activity;

class RenamedActivity extends Activity
{
    public const CREATED_AT = 'logged_at';

    public const UPDATED_AT = null;

    protected $table = 'renamed_log';
}

beforeEach(fn () => useSpatiesLog());

it('is the default', function () {
    expect((require __DIR__.'/../../../config/reconcile.php')['change_log'])->toBe(SpatieChangeLog::class)
        ->and(app(ChangeLog::class))->toBeInstanceOf(SpatieChangeLog::class);
});

it('writes entries in the form of spatie', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    $customer->update(['name' => 'Piet']);
    $row = DB::table('activity_log')->orderByDesc('id')->first();
    $column = Schema::hasColumn('activity_log', 'attribute_changes') ? 'attribute_changes' : 'properties';

    expect($row?->log_name)->toBe('reconcile')
        ->and($row->event)->toBe('updated')->and($row->description)->toBe('updated')
        ->and($row->subject_type)->toBe(LoggedCustomer::class)->and($row->subject_id)->toBe($customer->id)
        ->and(json_decode($row->{$column}, true))->toBe(['attributes' => ['name' => 'Piet'], 'old' => ['name' => 'Jan']]);
});

it('leaves other notes in the log out', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    activity()->performedOn($customer)->event('updated')->log('changed by hand');
    activity('reconcile')->performedOn($customer)->log('a note without an event');
    activity('reconcile')->performedOn($customer)->event('called')->log('called');
    expect(DB::table('activity_log')->count())->toBe(4)->and($customer->history())->toHaveCount(1);
});

it('writes nothing while spatie is switched off, and the save goes through', function () {
    config()->set('activitylog.enabled', false);
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    expect($customer->exists)->toBeTrue()->and(DB::table('activity_log')->count())->toBe(0)->and($customer->history())->toBeEmpty();
});

it('uses the user that spatie finds', function () {
    $this->actingAs((new User)->forceFill(['id' => 5]));
    $resolver = collect(['Spatie\\Activitylog\\Support\\CauserResolver', 'Spatie\\Activitylog\\CauserResolver'])->first(class_exists(...));
    app((string) $resolver)->setCauser((new User)->forceFill(['id' => 9]));
    expect(LoggedCustomer::create(['name' => 'Jan'])->history()->first()?->by)->toBe(['type' => User::class, 'id' => 9]);
});

it('reads entries that version 4 wrote, after an upgrade', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    DB::table('activity_log')->insert([
        'log_name' => 'reconcile', 'description' => 'updated', 'event' => 'updated', 'subject_type' => LoggedCustomer::class, 'subject_id' => $customer->id,
        'properties' => json_encode(['attributes' => ['name' => 'Piet'], 'old' => ['name' => 'Jan'], 'merge' => ['from' => 2]]),
        'created_at' => now()->addHour(), 'updated_at' => now()->addHour(),
    ]);
    $entry = $customer->history()->first();
    expect($entry?->new)->toBe(['name' => 'Piet'])->and($entry?->old)->toBe(['name' => 'Jan'])->and($entry?->merge)->toBe(['from' => 2]);
});

it('works in strict mode', function () {
    Model::shouldBeStrict();

    try {
        $customer = LoggedCustomer::create(['name' => 'Jan']);
        $customer->update(['name' => 'Piet']);
        expect($customer->history()->map(fn (LogEntry $entry): LogEvent => $entry->event)->all())->toBe([LogEvent::Updated, LogEvent::Created]);
    } finally {
        Model::shouldBeStrict(false);
    }
});

it('goes by the time, also when the keys of the log say nothing about the order', function () {
    $customer = LoggedCustomer::create(['name' => 'first']);
    $customer->update(['name' => 'last']);
    DB::table('activity_log')->where('event', 'created')->update(['created_at' => '2026-12-16 11:40:00', 'id' => 99]);
    DB::table('activity_log')->where('event', 'updated')->update(['created_at' => '2026-12-16 11:41:00']);
    expect($customer->history()->first()?->new)->toBe(['name' => 'last']);
});

it('uses the activity model of the app', function () {
    Schema::create('renamed_log', function (Blueprint $table) {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject');
        $table->nullableMorphs('causer');
        $table->string('event')->nullable();
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->uuid('batch_uuid')->nullable();
        $table->timestamp('logged_at')->nullable();
    });
    config()->set('activitylog.activity_model', RenamedActivity::class);
    $this->travelTo('2026-12-16 11:40:00');
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    expect(DB::table('activity_log')->count())->toBe(0)
        ->and($customer->history()->first()?->toArray()['at'])->toBe('2026-12-16T11:40:00+00:00');
});

it('writes straight away, so that a save that was rolled back leaves no entry', function () {
    config()->set('activitylog.buffer.enabled', true);
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    expect($customer->history())->toHaveCount(1);

    rescue(fn () => DB::transaction(function () use ($customer): never {
        $customer->update(['name' => 'Piet']);
        throw new LogicException;
    }), report: false);
    $buffer = 'Spatie\\Activitylog\\Support\\ActivityBuffer';
    class_exists($buffer) && app($buffer)->flush();

    expect(DB::table('activity_log')->count())->toBe(1)->and(config('activitylog.buffer.enabled'))->toBeTrue();
});

it('puts the buffer back when an entry could not be written', function () {
    config()->set('activitylog.buffer.enabled', true);
    Schema::drop('activity_log');
    expect(fn () => LoggedCustomer::create(['name' => 'Jan']))->toThrow('activity_log')
        ->and(config('activitylog.buffer.enabled'))->toBeTrue();
});

it('does not make up a time for an entry that has none', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    DB::table('activity_log')->update(['created_at' => null]);
    expect(fn () => $customer->history())->toThrow(UnreadableValue::class, 'created_at');
});
