<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Log\LogEvent;
use IonDonos\Reconcile\ReconcileServiceProvider;
use IonDonos\Reconcile\Tests\Fixtures\ArrayChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedAccount;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedOrder;
use IonDonos\Reconcile\Tests\Fixtures\Status;

/**
 * Some changes to a record with a number for a key and one with a text, and what their histories say.
 *
 * @return list<list<array<string, mixed>>>
 */
function someChanges(): array
{
    DB::table('customers')->delete();
    DB::table('accounts')->delete();

    test()->actingAs((new User)->forceFill(['id' => 5]));
    $customer = LoggedCustomer::create(['id' => 7, 'name' => 'Jan', 'vip' => true, 'settings' => ['list' => [], 'ratio' => 1.5], 'status' => Status::Active]);
    $customer = LoggedCustomer::findOrFail(7);
    $customer->update(['name' => 'Zoë', 'vip' => false, 'phone' => '06 1', 'settings' => null]);
    LoggedCustomer::query()->select('id')->findOrFail(7)->update(['phone' => null]);
    $customer->delete();
    $customer->restore();

    test()->actingAs((new User)->forceFill(['id' => 'u-5']));
    $account = LoggedAccount::create(['code' => 'a-1', 'name' => 'x']);
    $account->update(['name' => 'y']);

    return array_map(
        fn (LoggedCustomer|LoggedAccount $record): array => $record->history()->map(fn (LogEntry $entry): array => [...$entry->toArray(), 'at' => null])->all(),
        [$customer, $account],
    );
}

it('gives the same history from every log', function (Closure $use) {
    config()->set('reconcile.change_log', ArrayChangeLog::class);
    $expected = someChanges();
    expect(array_map(count(...), $expected))->toBe([5, 2]);

    $use();
    app()->forgetScopedInstances();
    expect(someChanges())->toBe($expected);
})->with('logs');

it('remembers when', function (Closure $use) {
    $use();
    $this->travelTo('2026-12-16 11:40:00');
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    $this->travel(1)->hours();
    expect($customer->history()->first()?->toArray()['at'])->toBe('2026-12-16T11:40:00+00:00');
})->with('logs');

it('has no history before the record is saved, in any log', function (Closure $use) {
    $use();
    LoggedCustomer::create(['name' => 'Jan']);
    expect((new LoggedCustomer)->history())->toBeEmpty();
})->with('logs');

it('gives a round number in the same form from every log', function (Closure $use) {
    $use();
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    app(ChangeLog::class)->write($customer, new LogEntry(LogEvent::Updated, ['price' => 1.5], ['price' => 2.0], new DateTimeImmutable));
    expect($customer->history()->first()?->old)->toBe(['price' => 1.5])
        ->and($customer->history()->first()?->new)->toBe(['price' => 2]);
})->with('logs');

it('gives the newest entries when asked for a few', function (Closure $use) {
    $use();
    $customer = LoggedCustomer::create(['name' => 'a']);
    array_map(fn (string $name) => $customer->update(['name' => $name]), ['b', 'c', 'd']);
    expect($customer->history(2)->map(fn (LogEntry $entry): mixed => $entry->new['name'])->all())->toBe(['d', 'c'])
        ->and($customer->history())->toHaveCount(4);
})->with('logs');

it('keeps the records of two classes with the same key apart', function (Closure $use) {
    $use();
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    $order = LoggedOrder::create(['customer_id' => $customer->id, 'status' => 'open']);
    expect($order->getKey())->toBe($customer->getKey())
        ->and($order->history()->first()?->new)->toBe(['customer_id' => 1, 'status' => 'open'])
        ->and($customer->history()->first()?->new)->toBe(['name' => 'Jan']);
})->with('logs');

it('forgets the entry of a save that was rolled back', function (Closure $use) {
    $use();
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    rescue(fn () => DB::transaction(function () use ($customer): never {
        $customer->update(['name' => 'Piet']);
        throw new LogicException;
    }), report: false);
    expect($customer->history())->toHaveCount(1);
})->with('logs');

it('publishes the migration of our own table, and does not run it', function () {
    expect(Schema::hasTable('reconcile_changes'))->toBeFalse()
        ->and(ServiceProvider::pathsToPublish(ReconcileServiceProvider::class, 'reconcile-migrations'))->toHaveCount(1);
});
