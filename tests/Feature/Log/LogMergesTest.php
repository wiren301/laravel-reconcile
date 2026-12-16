<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Eloquent\LogsChanges;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Log\LogEvent;
use IonDonos\Reconcile\Tests\Fixtures\ArrayChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedOrder;

class LoggedCoupon extends Model
{
    use LogsChanges;
    use Reconcilable;
    use SoftDeletes;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'coupons';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected $guarded = [];
}

class BrokenChangeLog implements ChangeLog
{
    public function write(Model $record, LogEntry $entry): void
    {
        throw_if($entry->event === LogEvent::Merged, new LogicException('The log is full.'));
    }

    public function of(Model $record, ?int $limit = null): Collection
    {
        return new Collection;
    }
}

beforeEach(fn () => config()->set('reconcile.change_log', ArrayChangeLog::class));

/**
 * @return list<string>
 */
function eventsOf(Model $record): array
{
    return $record->history()->map(fn (LogEntry $entry): string => $entry->event->value)->all();
}

it('gives both records one entry', function (Closure $use) {
    $use();
    Customer::$configure = fn (Reconciliation $r) => $r->relation('orders');
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan de Vries', 'email' => 'j@x.nl'])];
    $order = $other->orders()->create(['status' => 'open']);
    Reconcile::merge($keep, $other)->apply();

    expect(eventsOf($keep))->toBe(['merged', 'created'])
        ->and($keep->history()->first()?->changes())->toBe([['path' => 'email', 'kind' => 'changed', 'old' => null, 'new' => 'j@x.nl']])
        ->and($keep->history()->first()?->merge)->toBe([
            'from' => $other->id,
            'moved' => ['orders' => [(string) $order->id]],
            'leftBehind' => ['orders' => []],
            'deleted' => ['orders' => []],
            'retired' => 'soft_delete',
        ])
        ->and(eventsOf($other))->toBe(['merged', 'created'])
        ->and($other->history()->first()?->changes())->toBe([['path' => 'email', 'kind' => 'changed', 'old' => 'j@x.nl', 'new' => null]])
        ->and($other->history()->first()?->merge)->toBe(['into' => $keep->id, 'retired' => 'soft_delete']);
})->with('logs');

it('logs a merge that changes no field', function (Closure $use) {
    $use();
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan'])];
    Reconcile::merge($keep, $other)->apply();
    expect(eventsOf($keep))->toBe(['merged', 'created'])->and($keep->history()->first()?->changes())->toBe([])
        ->and($other->history()->first()?->merge)->toBe(['into' => $keep->id, 'retired' => 'soft_delete']);
})->with('logs');

it('keeps the last values of a record it deletes for good', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete);
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Piet', 'email' => 'p@x.nl', 'secret' => 'x'])];
    Reconcile::merge($keep, $other)->apply();

    expect(eventsOf($other))->toBe(['merged', 'created'])
        ->and($other->history()->first()?->changes())->toBe([
            ['path' => 'name', 'kind' => 'removed', 'old' => 'Piet', 'new' => null],
            ['path' => 'email', 'kind' => 'removed', 'old' => 'p@x.nl', 'new' => null],
            ['path' => 'vip', 'kind' => 'removed', 'old' => false, 'new' => null],
        ])
        ->and($other->history()->first()?->merge)->toBe(['into' => $keep->id, 'retired' => 'delete']);
});

it('logs a merge that marks the other record', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Piet'])];
    Reconcile::merge($keep, $other)->apply();
    expect(eventsOf($keep))->toBe(['merged', 'created'])->and(eventsOf($other))->toBe(['merged', 'created'])
        ->and($other->history()->first()?->toArray()['changes'])->toBe([])
        ->and($other->history()->first()?->merge)->toBe(['into' => $keep->id, 'retired' => 'mark']);
});

it('logs nothing when the merge is rolled back', function (Closure $use) {
    $use();
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Piet'])];
    rescue(fn () => DB::transaction(function () use ($keep, $other): never {
        Reconcile::merge($keep, $other)->apply();
        throw new LogicException;
    }), report: false);
    expect(eventsOf($keep))->toBe(['created'])->and(eventsOf($other))->toBe(['created']);
})->with('logs');

it('saves nothing when the merge cannot be logged', function () {
    config()->set('reconcile.change_log', BrokenChangeLog::class);
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Piet', 'phone' => '06 1'])];
    expectNothingWritten(Reconcile::merge($keep, $other), LogicException::class, 'The log is full.');
});

it('stops on a wrong setup before the merge', function () {
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan'])];
    Customer::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
    config()->set('reconcile.change_log', stdClass::class);
    app()->forgetScopedInstances();
    $transactions = 0;
    DB::connection()->beforeStartingTransaction(function () use (&$transactions): void {
        $transactions++;
    });
    expect(fn () => Reconcile::merge($keep, $other)->apply())->toThrow(InvalidConfiguration::class, 'change_log')->and($transactions)->toBe(0);
});

it('logs rows that are saved one by one, and not rows that move in bulk', function (bool $rowByRow) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('loggedOrders', rowByRow: $rowByRow);
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan'])];
    $order = LoggedOrder::create(['customer_id' => $other->id, 'status' => 'open']);
    Reconcile::merge($keep, $other)->apply();

    expect($order->fresh()?->customer_id)->toBe($keep->id)
        ->and(eventsOf($order))->toBe($rowByRow ? ['updated', 'created'] : ['created']);

    if ($rowByRow) {
        expect($order->history()->first()?->changes())->toBe([['path' => 'customer_id', 'kind' => 'changed', 'old' => $other->id, 'new' => $keep->id]]);
    }
})->with([true, false]);

it('needs no log for a model without the trait', function () {
    config()->set('reconcile.change_log', stdClass::class);
    [$keep, $other] = [Customer::create(['name' => 'Jan']), Customer::create(['name' => 'Piet', 'phone' => '06 1'])];
    Reconcile::merge($keep, $other)->apply();
    expect($keep->fresh()?->phone)->toBe('06 1')->and(ArrayChangeLog::$entries)->toBe([]);
});

it('puts what an observer changed in the entry of the merge', function () {
    LoggedCustomer::updated(function (LoggedCustomer $customer): void {
        LoggedCustomer::query()->whereKey($customer->id)->whereNull('nickname')->first()?->update(['nickname' => 'x']);
    });
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan', 'phone' => '06 1'])];
    Reconcile::merge($keep, $other)->apply();

    expect(eventsOf($keep))->toBe(['merged', 'created'])
        ->and(array_keys($keep->history()->first()->new ?? []))->toBe(['nickname', 'phone']);
});

it('logs what an observer changed on a third record during a merge', function () {
    $third = LoggedCustomer::create(['name' => 'Kees']);
    LoggedCustomer::deleted(function () use ($third): void {
        $third->update(['name' => 'Klaas']);
    });
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan'])];
    Reconcile::merge($keep, $other)->apply();
    expect(eventsOf($third))->toBe(['updated', 'created']);
});

it('logs a merge inside a merge, and goes on with the first', function () {
    [$a, $b] = [LoggedCustomer::create(['name' => 'a']), LoggedCustomer::create(['name' => 'b'])];
    $isDone = false;
    LoggedCustomer::updated(function () use ($a, $b, &$isDone): void {
        if (! $isDone) {
            $isDone = true;
            Reconcile::merge($a, $b)->apply();
        }
    });
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Jan', 'phone' => '06 1'])];
    LoggedCustomer::deleted(fn (LoggedCustomer $deleted) => $deleted->is($b) ? LoggedCustomer::findOrFail($keep->id)->update(['email' => 'jan@example.nl']) : null);
    Reconcile::merge($keep, $other)->apply();
    expect([eventsOf($a), eventsOf($b), eventsOf($keep), eventsOf($other)])->toBe(array_fill(0, 4, ['merged', 'created']))
        ->and($keep->history()->first()?->new)->toBe(['email' => 'jan@example.nl', 'phone' => '06 1']);
});

it('logs a record with the same key on another connection during a merge', function () {
    config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
    Schema::connection('second')->create('customers', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
        $table->softDeletes();
    });
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Piet'])];
    LoggedCustomer::deleted(function () use ($keep): void {
        (new LoggedCustomer)->setConnection('second')->forceFill(['id' => $keep->id, 'name' => 'Klaas'])->save();
    });
    Reconcile::merge($keep, $other)->apply();
    expect(eventsOf($keep))->toBe(['merged', 'created', 'created']);
});

it('logs a merge of records with binary keys', function () {
    useOwnTable();
    Schema::create('coupons', function (Blueprint $table) {
        $table->binary('code')->primary();
        $table->string('name')->nullable();
        $table->softDeletes();
    });
    [$keep, $other] = [LoggedCoupon::create(['code' => "\xff\x01"]), LoggedCoupon::create(['code' => "\xff\x02", 'name' => 'x'])];
    Reconcile::merge($keep, $other)->apply();
    expect($keep->history()->first()?->merge['from'] ?? null)->toBe('ff02')
        ->and($other->history()->first()?->merge['into'] ?? null)->toBe('ff01');
});

it('logs again after a merge that failed', function () {
    [$keep, $other] = [LoggedCustomer::create(['name' => 'Jan']), LoggedCustomer::create(['name' => 'Piet', 'phone' => '06 1'])];
    $isCancelled = true;
    LoggedCustomer::deleting(function () use (&$isCancelled): ?bool {
        return $isCancelled ? false : null;
    });
    expect(fn () => Reconcile::merge($keep, $other)->apply())->toThrow(CannotMerge::class);
    $isCancelled = false;
    $keep->update(['name' => 'Jan K.']);
    $other->delete();
    expect(eventsOf($keep))->toBe(['updated', 'created'])->and(eventsOf($other))->toBe(['deleted', 'created']);
});
