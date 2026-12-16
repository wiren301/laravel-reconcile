<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Rule;
use IonDonos\Reconcile\Eloquent\LogsChanges;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Exceptions\InvalidConfiguration;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Log\LogEvent;
use IonDonos\Reconcile\Tests\Fixtures\ArrayChangeLog;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedOrder;
use IonDonos\Reconcile\Tests\Fixtures\Models\LoggedTag;
use IonDonos\Reconcile\Tests\Fixtures\Models\TwiceLogged;
use IonDonos\Reconcile\Tests\Fixtures\Status;

class LoggedLogin extends User
{
    use LogsChanges;

    public $timestamps = false;

    protected $table = 'logins';

    protected $guarded = [];

    protected $casts = ['password' => 'hashed'];
}

beforeEach(fn () => config()->set('reconcile.change_log', ArrayChangeLog::class));

it('logs what changed, from what and to what', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'phone' => '06 123']);
    $this->travelTo('2026-12-16 11:40:00');
    $customer->update(['phone' => '06 999']);

    expect($customer->history()->first()?->toArray())->toBe([
        'event' => 'updated',
        'at' => '2026-12-16T11:40:00+00:00',
        'by' => null,
        'changes' => [['path' => 'phone', 'kind' => 'changed', 'old' => '06 123', 'new' => '06 999']],
        'merge' => null,
    ]);
});

it('logs nothing when the rules call it the same', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'email' => 'jan@x.nl']);
    $before = $customer->history()->count();
    $customer->update(['name' => ' Jan ', 'email' => 'JAN@x.nl']);
    $this->travel(1)->hours();
    $customer->touch();

    expect($customer->fresh()?->name)->toBe(' Jan ')->and($customer->history())->toHaveCount($before);
});

it('logs only the fields that differ', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'phone' => '06 1']);
    $customer->update(['name' => ' Jan ', 'phone' => '06 2']);
    expect($customer->history()->first()?->new)->toBe(['phone' => '06 2']);
});

it('leaves out hidden and ignored fields', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->ignore('nickname');
    $customer = LoggedCustomer::create(['name' => 'Jan', 'phone' => null]);
    $customer->update(['secret' => 'x', 'nickname' => 'y', 'phone' => '06 1']);
    expect($customer->history()->first()?->new)->toBe(['phone' => '06 1'])
        ->and($customer->history()->first()?->old)->toBe(['phone' => null]);
});

it('logs a hidden field that the model includes', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->include('secret');
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    $customer->update(['secret' => 'x']);
    expect($customer->history()->first()?->new)->toBe(['secret' => 'x']);
});

it('logs that a password changed, without the hash, and nothing of a remember token', function () {
    Schema::create('logins', function (Blueprint $table) {
        $table->id();
        $table->string('password');
        $table->string('remember_token')->nullable();
    });
    $login = LoggedLogin::create(['password' => 'one', 'remember_token' => 'token-one']);
    $login->update(['password' => 'two', 'remember_token' => 'token-two']);
    $login->update(['remember_token' => 'token-three']);
    $login->delete();

    expect($login->history()->map(fn (LogEntry $entry): array => [$entry->event->value, $entry->old, $entry->new])->all())->toBe([
        ['deleted', ['password' => 'a hashed value'], []],
        ['updated', ['password' => 'a hashed value'], ['password' => 'a hashed value']],
        ['created', [], ['password' => 'a hashed value']],
    ]);
});

it('keeps a hash out when a rule cannot read it', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->rule('phone', new class implements Rule
    {
        public function normalize(mixed $value): mixed
        {
            throw new LogicException('not for hashes');
        }
    });
    $customer = LoggedCustomer::create(['name' => 'Jan'])->mergeCasts(['phone' => 'hashed']);
    $customer->update(['phone' => 'one']);
    $customer->update(['phone' => 'two']);
    $customer->delete();
    expect($customer->history()->map(fn (LogEntry $entry): array => [$entry->old['phone'] ?? null, $entry->new['phone'] ?? null])->all())
        ->toBe([['a hashed value', null], ['a hashed value', 'a hashed value'], [null, 'a hashed value'], [null, null]]);
});

it('logs an encrypted value as it is stored', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'private_note' => 'plain-one']);
    $stored = $customer->getAttributes()['private_note'];
    $customer->update(['private_note' => 'plain-two']);
    $entry = $customer->history()->first();

    expect($entry?->old)->toBe(['private_note' => $stored])
        ->and($entry?->new)->toBe(['private_note' => $customer->getAttributes()['private_note']])
        ->and(serialize(ArrayChangeLog::$entries))->not->toContain('plain-one')->not->toContain('plain-two');
});

it('logs nothing when a value is only encrypted again', function () {
    // With an older key around, Eloquent saves an encrypted value again even when it is the same.
    config()->set('app.previous_keys', ['base64:'.base64_encode(str_repeat('b', 32))]);
    app()->forgetInstance('encrypter');
    $customer = LoggedCustomer::create(['name' => 'Jan', 'private_note' => 'same']);
    $stored = $customer->getAttributes()['private_note'];
    $customer->update(['private_note' => 'same']);

    expect($customer->fresh()?->getAttributes()['private_note'])->not->toBe($stored)
        ->and($customer->history()->first()?->event)->toBe(LogEvent::Created);
});

it('shows values the way the casts give them, in the order of the table', function () {
    $customer = LoggedCustomer::create(['name' => 'Jan', 'settings' => ['a' => 1], 'vip' => '0', 'status' => Status::Active, 'born_on' => '1990-01-02']);
    $customer->update(['settings' => ['a' => 2], 'vip' => '1', 'status' => Status::Inactive, 'born_on' => '1990-01-03']);

    expect($customer->history()->first()?->new)->toBe([
        'vip' => true, 'status' => 'inactive', 'born_on' => '1990-01-03T00:00:00.000000+00:00', 'settings' => ['a' => 2],
    ]);
});

it('knows who did it', function (?Closure $user, ?array $by) {
    if ($user !== null) {
        $this->actingAs($user());
    }

    expect(LoggedCustomer::create(['name' => 'Jan'])->history()->first()?->by)->toBe($by);
})->with([
    'nobody' => [null, null],
    'a model' => [fn () => (new User)->forceFill(['id' => 5]), ['type' => User::class, 'id' => 5]],
    'another user object' => [fn () => new GenericUser(['id' => 'u-5']), ['type' => GenericUser::class, 'id' => 'u-5']],
]);

it('uses the names of the morph map, and refuses a class that has to be in there before it is saved', function () {
    try {
        Relation::enforceMorphMap(['user' => User::class, 'customer' => LoggedCustomer::class]);
        $this->actingAs((new User)->forceFill(['id' => 5]));
        $customer = LoggedCustomer::create(['name' => 'Jan']);

        expect($customer->history()->first()?->by)->toBe(['type' => 'user', 'id' => 5])
            ->and(fn () => LoggedOrder::create(['customer_id' => $customer->id, 'status' => 'open']))->toThrow(ClassMorphViolationException::class)
            ->and(LoggedOrder::query()->count())->toBe(0);

        Relation::morphMap(['customer' => LoggedCustomer::class], false);
        expect(fn () => LoggedCustomer::create(['name' => 'Piet']))->toThrow(ClassMorphViolationException::class)
            ->and(DB::table('customers')->count())->toBe(1);
    } finally {
        Relation::requireMorphMap(false);
        Relation::morphMap([], false);
    }
});

it('works without Reconcilable', function () {
    $order = LoggedOrder::create(['customer_id' => Customer::create(['name' => 'Jan'])->id, 'status' => 'open']);
    $order->update(['status' => 'paid']);
    expect($order->history()->first()?->changes())->toBe([['path' => 'status', 'kind' => 'changed', 'old' => 'open', 'new' => 'paid']]);
});

it('has no history before the record is saved', function () {
    LoggedCustomer::create(['name' => 'Jan']);
    expect((new LoggedCustomer)->history())->toBeEmpty();
});

it('refuses a wrong setup before anything is saved', function (Closure $save, string $table, string $message) {
    $customer = Customer::create(['name' => 'Jan']);
    DB::table('tags')->insert(['name' => 'x']);
    $before = DB::table($table)->count();

    expect(fn () => $save($customer->id))->toThrow(InvalidConfiguration::class, $message)
        ->and(DB::table($table)->count())->toBe($before);
})->with([
    'another class for a log' => [function () {
        config()->set('reconcile.change_log', stdClass::class);
        LoggedCustomer::create(['name' => 'Piet']);
    }, 'customers', 'change_log'],
    'the trait of spatie too' => [fn (int $id) => TwiceLogged::create(['customer_id' => $id, 'status' => 'open']), 'orders', 'LogsActivity'],
    'a table without the key' => [fn (int $id) => LoggedTag::create(['customer_id' => $id, 'tag_id' => 1]), 'customer_tag', 'no key of one column'],
    'a model without a key' => [fn (int $id) => (new LoggedTag(['customer_id' => $id, 'tag_id' => 1]))->setKeyName(null)->save(), 'customer_tag', 'no key of one column'],
    'a model with a key of two columns' => [fn (int $id) => (new LoggedTag(['customer_id' => $id, 'tag_id' => 1]))->setKeyName(['customer_id', 'tag_id'])->save(), 'customer_tag', 'no key of one column'],
]);

it('refuses a wrong setup before an update or a delete too', function (string $action) {
    $customer = LoggedCustomer::create(['name' => 'Jan']);
    config()->set('reconcile.change_log', stdClass::class);
    app()->forgetScopedInstances();

    expect(fn () => $action === 'delete' ? $customer->delete() : $customer->update(['name' => 'Piet']))->toThrow(InvalidConfiguration::class)
        ->and(LoggedCustomer::query()->where('name', 'Jan')->count())->toBe(1);
})->with(['update', 'delete']);
