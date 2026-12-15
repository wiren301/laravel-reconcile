<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeKind;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\PickPolicy;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Eloquent\Conflict;
use IonDonos\Reconcile\Eloquent\ConflictKind;
use IonDonos\Reconcile\Eloquent\Fingerprint;
use IonDonos\Reconcile\Eloquent\MergePreview;
use IonDonos\Reconcile\Eloquent\ModelDescriber;
use IonDonos\Reconcile\Eloquent\ModelMerge;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Eloquent\Shared;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Exceptions\ClassMismatch;
use IonDonos\Reconcile\Exceptions\InvalidPick;
use IonDonos\Reconcile\Exceptions\ReconcileException;
use IonDonos\Reconcile\Exceptions\StaleMerge;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Account;
use IonDonos\Reconcile\Tests\Fixtures\Models\CastAddress;
use IonDonos\Reconcile\Tests\Fixtures\Models\CastTag;
use IonDonos\Reconcile\Tests\Fixtures\Models\CountedOrder;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;
use IonDonos\Reconcile\Tests\Fixtures\Status;

beforeEach(fn () => Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('tags')->relation('addresses', pairOn: ['line_1']));

/**
 * @param  array<string, mixed>  $keep
 * @param  array<string, mixed>  $other
 * @return array{Customer, Customer}
 */
function twoCustomers(array $keep = [], array $other = []): array
{
    return [Customer::create(['name' => 'a', ...$keep]), Customer::create(['name' => 'b', ...$other])];
}

/**
 * Takes the other side of everything it may be asked about, and remembers the paths.
 */
function takingPolicy(): PickPolicy
{
    return new class implements PickPolicy
    {
        /** @var list<string> */
        public array $asked = [];

        public function choose(Change $change, Sameness $sameness): Choice
        {
            $this->asked[] = $change->path();

            return $change->kind === ChangeKind::Removed ? Choice::Keep : Choice::Take;
        }
    };
}

function usePolicy(PickPolicy $policy): void
{
    app()->instance('test-policy', $policy);
    config()->set('reconcile.default_pick', 'test-policy');
}

/**
 * A second database with the same tables, and two other customers under the same keys in the default one.
 */
function useSecondDatabase(string $database = ':memory:'): void
{
    config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true]);
    $migration = dirname(__DIR__, 2).'/database/migrations/2026_12_14_000000_create_fixture_tables.php';
    DB::usingConnection('second', fn () => (require $migration)->up());
    twoCustomers(['name' => 'not this one'], ['name' => 'nor this one']);
}

describe('preview', function () {
    it('previews filled blanks, moving rows and paired rows', function () {
        [$keep, $other] = twoCustomers(other: ['phone' => '0612345678']);
        $order = $other->orders()->create(['status' => 'open']);
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'Utrecht']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'Gouda']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices)->toBe(['name' => 'keep', 'phone' => 'take'])
            ->and(paths($preview->fields))->toBe(['name', 'phone'])
            ->and($preview->moving['orders'])->toBe([(string) $order->id])
            ->and($preview->paired['addresses'][0]['key'])->toBe('Main 1')
            ->and($preview->paired['addresses'][0]['choice'])->toBe('leave')
            ->and(paths($preview->paired['addresses'][0]['changes']))->toBe(['addresses[Main 1].city'])
            ->and($preview->staying['addresses'])->toBe([['key' => 'Main 1', 'reason' => 'paired']])
            ->and($preview->isBlocked())->toBeFalse();
    });

    it('lists every named relation, with nothing for one without rows', function () {
        $preview = Reconcile::merge(...twoCustomers())->preview();
        $none = ['orders' => [], 'tags' => [], 'addresses' => []];
        expect($preview->moving)->toBe($none)->and($preview->staying)->toBe($none)->and($preview->paired)->toBe($none)
            ->and([$preview->conflicts, $preview->uniqueMoves])->toBe([[], []]);
    });

    it('lists a row picked to stay, next to the rows that move', function () {
        [$keep, $other] = twoCustomers();
        $keep->orders()->create(['status' => 'mine']);
        [$first, $second] = $other->orders()->createMany([['status' => 'open'], ['status' => 'open']])->all();
        $preview = Reconcile::merge($keep, $other)->pick("orders[{$first->id}]", Choice::Leave)->preview();
        expect($preview->moving['orders'])->toBe([(string) $second->id])
            ->and($preview->staying['orders'])->toBe([['key' => (string) $first->id, 'reason' => 'picked']])
            ->and($preview->paired['orders'])->toBe([]);
    });

    it('moves the rows a scope or a soft delete hides', function () {
        [$keep, $other] = twoCustomers();
        [$hidden, $deleted] = $other->orders()->createMany([['status' => 'open', 'archived' => true], ['status' => 'open']])->all();
        $deleted->delete();
        expect(Reconcile::merge($keep, $other)->preview()->moving['orders'])->toBe([(string) $hidden->id, (string) $deleted->id]);
    });

    it('previews a model without relations', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        $preview = Reconcile::merge(Vendor::create(vendorRow('a', 'a')), Vendor::create(vendorRow('b', 'b', 'b@x.nl')))->preview();
        expect($preview->fieldChoices)->toBe(['name' => 'keep', 'slug' => 'keep', 'email' => 'take'])
            ->and([$preview->moving, $preview->staying, $preview->paired])->toBe([[], [], []]);
    });

    it('can be sent to a page', function () {
        [$keep, $other] = twoCustomers(other: ['phone' => '06']);
        $order = $other->orders()->create(['status' => 'open']);
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'y']);
        $none = fn (string $table): array => ['kind' => 'empty_link', 'table' => $table, 'columns' => ['customer_id'], 'count' => 0, 'detail' => "No rows in {$table} point at ".Customer::class." {$other->id} through customer_id. For a record that has them, name the relation, or leave them with ignoreLink('{$table}', 'customer_id')."];
        expect(json_decode(json_encode(Reconcile::merge($keep, $other)->preview()->toArray(), JSON_THROW_ON_ERROR), true))->toBe([
            'fields' => [
                ['path' => 'name', 'kind' => 'changed', 'old' => 'a', 'new' => 'b'],
                ['path' => 'phone', 'kind' => 'changed', 'old' => null, 'new' => '06'],
            ],
            'fieldChoices' => ['name' => 'keep', 'phone' => 'take'],
            'moving' => ['orders' => [(string) $order->id], 'tags' => [], 'addresses' => []],
            'staying' => ['orders' => [], 'tags' => [], 'addresses' => [['key' => 'Main 1', 'reason' => 'paired']]],
            'paired' => ['orders' => [], 'tags' => [], 'addresses' => [[
                'key' => 'Main 1',
                'choice' => 'leave',
                'changes' => [['path' => 'addresses[Main 1].city', 'kind' => 'changed', 'old' => 'x', 'new' => 'y']],
            ]]],
            'conflicts' => [],
            'notes' => [$none('invoices'), $none('profiles')],
            'uniqueMoves' => [],
        ]);
    });

    it('is blocked as soon as there is a conflict', function () {
        $preview = fn (array $conflicts) => new MergePreview(new ChangeSet([]), [], [], [], [], $conflicts);
        expect($preview([])->isBlocked())->toBeFalse()->and($preview([new Conflict(ConflictKind::UnknownLink, 'invoices', ['customer_id'], 1, 'why')])->isBlocked())->toBeTrue();
    });

    it('writes nothing', function () {
        [$keep, $other] = twoCustomers(other: ['phone' => '06']);
        $other->orders()->create(['status' => 'open']);
        DB::enableQueryLog();
        ModelMerge::fromArray(Reconcile::merge($keep, $other)->toArray())->preview();
        expect(collect(DB::getQueryLog())->pluck('query')->reject(fn (string $query): bool => str_starts_with($query, 'select')))->toBeEmpty();
    });
});

describe('paired rows', function () {
    it('refuses a pick inside a related row, and keeps such changes by default', function () {
        [$keep, $other] = twoCustomers();
        $tag = Tag::create(['name' => 'x']);
        $keep->tags()->attach($tag, ['role' => null]);
        $other->tags()->attach($tag, ['role' => 'owner']);
        $merge = Reconcile::merge($keep, $other);
        expect($merge->choice("tags[{$tag->id}].role"))->toBe(Choice::Keep)
            ->and($merge->pick("tags[{$tag->id}].role", Choice::Keep)->picks())->toBe($merge->picks())
            ->and(fn () => $merge->pick("tags[{$tag->id}].role", Choice::Take))->toThrow(InvalidPick::class, 'related rows')
            ->and(fn () => $merge->withPicks(["tags[{$tag->id}].role" => 'take']))->toThrow(InvalidPick::class, 'related rows');
    });

    it('lets a paired row be picked for deletion, and nothing else', function () {
        [$keep, $other] = twoCustomers();
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'y']);
        $merge = Reconcile::merge($keep, $other);
        $deleted = $merge->pick('addresses[Main 1]', Choice::Delete);
        expect($deleted->preview()->paired['addresses'][0]['choice'])->toBe('delete')
            ->and($deleted->preview()->staying['addresses'])->toBe([])
            ->and($deleted->pick('addresses[Main 1]', Choice::Leave)->choice('addresses[Main 1]'))->toBe(Choice::Leave)
            ->and($merge->choice('addresses[Main 1]'))->toBe(Choice::Leave)
            ->and(fn () => $merge->pick('addresses[Main 1]', Choice::Take))->toThrow(InvalidPick::class, 'addresses[Main 1]')
            ->and(fn () => $merge->pick('addresses[Main 1]', Choice::Keep))->toThrow(InvalidPick::class, 'addresses[Main 1]');
    });

    it('lists a paired row that is equal in every field', function () {
        [$keep, $other] = twoCustomers(other: ['name' => 'a']);
        $tag = Tag::create(['name' => 'x']);
        $keep->tags()->attach($tag, ['role' => 'owner']);
        $other->tags()->attach($tag, ['role' => 'owner']);
        $merge = Reconcile::merge($keep, $other);
        expect($merge->changes()->isEmpty())->toBeTrue()
            ->and($merge->picks())->toBe(["tags[{$tag->id}]" => 'leave'])
            ->and($merge->preview()->paired['tags'][0]['key'])->toBe((string) $tag->id)
            ->and($merge->preview()->paired['tags'][0]['changes']->isEmpty())->toBeTrue();
    });

    it('starts from what the relation says about shared rows', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('tags', shared: Shared::Delete)->relation('profile', shared: Shared::Delete);
        [$keep, $other] = twoCustomers(other: ['name' => 'a']);
        $tag = Tag::create(['name' => 'x']);
        $keep->tags()->attach($tag);
        $other->tags()->attach($tag);
        $keep->profile()->create(['bio' => 'x']);
        $other->profile()->create(['bio' => 'x']);
        expect(Reconcile::merge($keep, $other)->picks())->toBe(["tags[{$tag->id}]" => 'delete', 'profile' => 'delete']);
    });

    it('cannot delete a row that moves', function () {
        [$keep, $other] = twoCustomers();
        $order = $other->orders()->create(['status' => 'open']);
        expect(fn () => Reconcile::merge($keep, $other)->pick("orders[{$order->id}]", Choice::Delete))->toThrow(InvalidPick::class, "orders[{$order->id}]");
    });

    it('cannot take a row only the kept record has, and does not list it', function () {
        [$keep, $other] = twoCustomers();
        $order = $keep->orders()->create(['status' => 'open']);
        $merge = Reconcile::merge($keep, $other);
        expect($merge->choice("orders[{$order->id}]"))->toBe(Choice::Keep)
            ->and([$merge->preview()->moving['orders'], $merge->preview()->staying['orders']])->toBe([[], []])
            ->and(fn () => $merge->pick("orders[{$order->id}]", Choice::Take))->toThrow(InvalidPick::class);
    });

    it('tells rows apart whose keys look like a path', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1']);
        [$keep, $other] = twoCustomers();
        foreach (['Main', 'Main].city', 'Main [1.5], \\'] as $line) {
            $keep->addresses()->create(['line_1' => $line, 'city' => 'x']);
            $other->addresses()->create(['line_1' => $line, 'city' => 'y']);
        }
        $merge = Reconcile::merge($keep, $other)->pick('addresses[Main].city]', Choice::Delete);
        $paired = collect($merge->preview()->paired['addresses']);
        expect($paired->pluck('choice', 'key')->all())->toBe(['Main' => 'leave', 'Main [1.5], \\' => 'leave', 'Main].city' => 'delete'])
            ->and($paired->map(fn (array $row): array => paths($row['changes']))->all())
            ->toBe([['addresses[Main].city'], ['addresses[Main [1.5], \\].city'], ['addresses[Main].city].city']])
            ->and(fn () => $merge->pick('addresses[Main].city', Choice::Delete))->toThrow(InvalidPick::class)
            ->and(ModelMerge::fromArray($merge->toArray())->picks())->toBe($merge->picks());
    });

    it('tells rows apart whose composite keys only differ in where a value ends', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1', 'city']);
        [$keep, $other] = twoCustomers(other: ['name' => 'a']);
        foreach ([$keep, $other] as $customer) {
            $customer->addresses()->createMany([['line_1' => 'a,b', 'city' => 'c'], ['line_1' => 'a', 'city' => 'b,c']]);
        }
        expect(Reconcile::merge($keep, $other)->pick('addresses[a\\,b,c]', Choice::Delete)->picks())
            ->toBe(['addresses[a,b\\,c]' => 'leave', 'addresses[a\\,b,c]' => 'delete']);
    });
});

describe('has-one', function () {
    beforeEach(fn () => Customer::$configure = fn (Reconciliation $r) => $r->relation('profile'));

    it('moves a has-one only the other record has, and keeps one only the kept record has', function () {
        [$a, $b] = twoCustomers();
        $profile = $b->profile()->create(['bio' => 'x']);
        $reverse = Reconcile::merge($b, $a);
        expect(Reconcile::merge($a, $b)->preview()->moving['profile'])->toBe([(string) $profile->id])
            ->and(Reconcile::merge($a, $b)->preview()->fieldChoices)->toBe(['name' => 'keep'])
            ->and($reverse->choice('profile'))->toBe(Choice::Keep)
            ->and($reverse->preview()->moving['profile'])->toBe([])
            ->and($reverse->preview()->staying['profile'])->toBe([])
            ->and(fn () => $reverse->pick('profile', Choice::Take))->toThrow(InvalidPick::class, 'profile');
    });

    it('leaves a has-one behind when its other side is not taken', function () {
        [$keep, $other] = twoCustomers();
        $profile = $other->profile()->create(['bio' => 'x']);
        $merge = Reconcile::merge($keep, $other)->pick('profile', Choice::Keep);
        expect($merge->preview()->moving['profile'])->toBe([])
            ->and($merge->preview()->staying['profile'])->toBe([['key' => (string) $profile->id, 'reason' => 'picked']])
            ->and(fn () => $merge->pick('profile', Choice::Delete))->toThrow(InvalidPick::class);
    });

    it('pairs the has-ones both records have, under the key of the other one', function (string $bio, array $changes) {
        [$keep, $other] = twoCustomers();
        $keep->profile()->create(['bio' => 'x']);
        $profile = $other->profile()->create(['bio' => $bio]);
        $merge = Reconcile::merge($keep, $other);
        $paired = $merge->preview()->paired['profile'];
        expect($merge->choice('profile'))->toBe(Choice::Leave)
            ->and($paired)->toHaveCount(1)
            ->and([$paired[0]['key'], $paired[0]['choice'], paths($paired[0]['changes'])])->toBe([(string) $profile->id, 'leave', $changes])
            ->and($merge->preview()->staying['profile'])->toBe([['key' => (string) $profile->id, 'reason' => 'paired']])
            ->and(paths($merge->preview()->fields))->toBe(['name'])
            ->and($merge->pick('profile', Choice::Delete)->preview()->staying['profile'])->toBe([])
            ->and(fn () => $merge->pick('profile', Choice::Take))->toThrow(InvalidPick::class, 'profile');
    })->with(['equal' => ['x', []], 'different' => ['y', ['profile.bio']]]);

    it('never fills a blank inside a has-one', function () {
        [$keep, $other] = twoCustomers();
        $keep->profile()->create(['bio' => null]);
        $other->profile()->create(['bio' => 'x']);
        $merge = Reconcile::merge($keep, $other);
        expect($merge->choice('profile.bio'))->toBe(Choice::Keep)
            ->and(fn () => $merge->pick('profile.bio', Choice::Take))->toThrow(InvalidPick::class, 'related rows');
    });
});

describe('picks', function () {
    it('returns a new merge for every pick', function () {
        $merge = Reconcile::merge(...twoCustomers(other: ['phone' => '06']));
        $merge->pick('phone', Choice::Keep);
        $merge->withPicks(['phone' => 'keep']);
        $merge->pickUsing(fn () => Choice::Keep);
        expect($merge->picks())->toBe(['name' => 'keep', 'phone' => 'take']);
    });

    it('changes only the given paths', function () {
        $merge = Reconcile::merge(...twoCustomers(other: ['phone' => '06']));
        expect($merge->withPicks(['name' => 'take'])->picks())->toBe(['name' => 'take', 'phone' => 'take'])
            ->and($merge->withPicks([])->picks())->toBe($merge->picks());
    });

    it('refuses a path that is not in the plan', function () {
        $merge = Reconcile::merge(...twoCustomers());
        expect(fn () => $merge->choice('nope'))->toThrow(InvalidPick::class, 'nope')
            ->and(fn () => $merge->pick('orders[99]', Choice::Take))->toThrow(InvalidPick::class, 'orders[99]')
            ->and(fn () => $merge->withPicks(['keep']))->toThrow(InvalidPick::class, 'Invalid pick at 0');
    });

    it('refuses a choice from outside that is no choice at all', function (mixed $choice) {
        [$keep, $other] = twoCustomers();
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'y']);
        $merge = Reconcile::merge($keep, $other);
        expect(fn () => $merge->withPicks(['name' => $choice]))->toThrow(InvalidPick::class, 'Invalid pick at name: unknown choice.')
            ->and(fn () => $merge->withPicks(['addresses[Main 1]' => $choice]))->toThrow(InvalidPick::class, 'Invalid pick at addresses[Main 1]: unknown choice.');
    })->with(['unknown' => 'steal', 'null' => null, 'number' => 1, 'list' => [['leave']], 'object' => new stdClass]);

    it('asks a function about fields, and about rows and a has-one that only the other record has', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', pairOn: ['line_1'])->relation('profile')->relation('avatar');
        [$keep, $other] = twoCustomers();
        $mine = $keep->orders()->create(['status' => 'open']);
        $theirs = $other->orders()->create(['status' => 'open']);
        foreach ([$keep, $other] as $customer) {
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => $customer->name]);
            $customer->avatar()->create(['path' => $customer->name]);
        }
        $other->profile()->create(['bio' => 'x']);
        $asked = [];
        $merge = Reconcile::merge($keep, $other)->pick('addresses[Main 1]', Choice::Delete)->pickUsing(function (Change $change) use (&$asked): Choice {
            $asked[] = $change->path();

            return Choice::Take;
        });
        expect($asked)->toBe(['name', "orders[{$theirs->id}]", 'profile'])
            ->and($merge->picks())->toEqualCanonicalizing([
                'name' => 'take', "orders[{$mine->id}]" => 'keep', "orders[{$theirs->id}]" => 'take', 'addresses[Main 1].city' => 'keep',
                'profile' => 'take', 'avatar.path' => 'keep', 'addresses[Main 1]' => 'delete', 'avatar' => 'leave',
            ])
            ->and($merge->choice('avatar'))->toBe(Choice::Leave)
            ->and($merge->choice('addresses[Main 1]'))->toBe(Choice::Delete)
            ->and($merge->choice('addresses[Main 1].city'))->toBe(Choice::Keep);
    });

    it('does not ask a function about a has-one the other record does not have', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('profile');
        [$keep, $other] = twoCustomers();
        $keep->profile()->create(['bio' => 'x']);
        $asked = [];
        $merge = Reconcile::merge($keep, $other)->pickUsing(function (Change $change) use (&$asked): Choice {
            $asked[] = $change->path();

            return Choice::Take;
        });
        expect($asked)->toBe(['name'])
            ->and($merge->picks())->toBe(['name' => 'take', 'profile' => 'keep'])
            ->and(fn () => $merge->pick('profile', Choice::Take))->toThrow(InvalidPick::class, 'profile');
    });

    it('never asks the configured policy about a change inside a related row', function () {
        usePolicy($policy = takingPolicy());
        Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1'])->relation('profile');
        [$keep, $other] = twoCustomers();
        foreach ([$keep, $other] as $customer) {
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => $customer->name]);
            $customer->profile()->create(['bio' => $customer->name]);
        }
        expect(Reconcile::merge($keep, $other)->picks())->toBe([
            'name' => 'take', 'addresses[Main 1].city' => 'keep', 'profile.bio' => 'keep', 'addresses[Main 1]' => 'leave', 'profile' => 'leave',
        ])->and($policy->asked)->toBe(['name']);
    });

    it('refuses a policy that takes a has-one the other record does not have', function () {
        usePolicy(takingPolicy());
        Customer::$configure = fn (Reconciliation $r) => $r->relation('profile');
        [$keep, $other] = twoCustomers();
        $keep->profile()->create(['bio' => 'x']);
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(InvalidPick::class, 'profile');
    });
});

describe('what can be merged', function () {
    it('refuses merges that make no sense', function (Closure $make, string $message) {
        [$keep, $other] = $make();
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(CannotMerge::class, $message);
    })->with([
        'same record' => [fn () => [$c = Customer::create(['name' => 'a']), $c], 'same'],
        'same record, loaded twice' => [fn () => [$c = Customer::create(['name' => 'a']), $c->fresh()], 'same'],
        'retired other' => [fn () => [Customer::create(['name' => 'a']), tap(Customer::create(['name' => 'b']))->delete()], 'other record is already retired'],
        'retired kept' => [fn () => [tap(Customer::create(['name' => 'a']))->delete(), Customer::create(['name' => 'b'])], 'kept record is already retired'],
        'different classes' => [fn () => [Customer::create(['name' => 'a']), Tag::create(['name' => 'b'])], 'Tag'],
        'no way to retire' => [fn () => [Vendor::create(vendorRow()), Vendor::create(vendorRow())], 'retire'],
        'kept never saved' => [fn () => [new Customer(['name' => 'a']), Customer::create(['name' => 'b'])], 'kept record is not in the database'],
        'other never saved' => [fn () => [Customer::create(['name' => 'a']), new Customer(['name' => 'b'])], 'other record is not in the database'],
        'never saved, under the key of another' => [fn () => [Customer::create(['name' => 'a']), new Customer(['id' => Customer::create(['name' => 'b'])->id])], 'other record is not in the database'],
        'no longer stored' => [fn () => [Customer::create(['name' => 'a']), tap(Customer::create(['name' => 'b']), fn ($c) => DB::table('customers')->delete($c->id))], 'other record is not in the database'],
        'loaded without its key' => [fn () => [Customer::create(['name' => 'a']), Customer::query()->firstOrFail(['name'])], 'other record is not in the database'],
    ]);

    it('names the class and both keys when it refuses, and no stored value', function (Closure $break, string $class) {
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
        [$keep, $other] = twoCustomers(['name' => 'Jansen'], ['name' => 'Pietersen']);
        $other = $break($other) ?? $other;
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(function (CannotMerge $e) use ($keep, $other, $class) {
            expect($e->getMessage())->toContain(Customer::class." {$keep->id}", "{$class} {$other->getKey()}")->not->toContain('Jansen')->not->toContain('Pietersen');
        });
    })->with([
        'retired' => [fn (Customer $other) => $other->delete() ? null : null, Customer::class],
        'gone' => [fn (Customer $other) => $other->forceDelete() ? null : null, Customer::class],
        'another class' => [fn () => Tag::create(['name' => 'Pietersen']), Tag::class],
        'another connection' => [fn (Customer $other) => $other->setConnection('second'), Customer::class],
    ]);

    it('refuses a record an earlier merge already marked', function (bool $markKept, string $message) {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$free, $marked] = [Vendor::create(vendorRow()), Vendor::create([...vendorRow(), 'merged_into_id' => 99])];
        expect(fn () => $markKept ? Reconcile::merge($marked, $free) : Reconcile::merge($free, $marked))->toThrow(CannotMerge::class, $message);
    })->with([[true, 'kept record is already retired'], [false, 'other record is already retired']]);

    it('needs soft deletes or another way to retire the other record', function (Closure $retire, bool $allowed) {
        Vendor::$configure = $retire;
        $merge = fn () => Reconcile::merge(Vendor::create(vendorRow()), Vendor::create(vendorRow()));
        $allowed ? expect($merge())->toBeInstanceOf(ModelMerge::class) : expect($merge)->toThrow(CannotMerge::class, Vendor::class);
    })->with([
        'soft delete without soft deletes' => [fn (Reconciliation $r) => $r->retire(Retire::SoftDelete), false],
        'mark' => [fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id'), true],
        'delete' => [fn (Reconciliation $r) => $r->retire(Retire::Delete), true],
    ]);

    it('refuses records on different connections, and accepts the same one by name', function () {
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
        [$keep, $other] = twoCustomers();
        expect(Reconcile::merge($keep, $other->fresh()->setConnection('testing')))->toBeInstanceOf(ModelMerge::class)
            ->and(fn () => Reconcile::merge($keep, $other->setConnection('second')))->toThrow(CannotMerge::class, 'connection');
    });

    it('refuses a model and a plain object', function () {
        expect(fn () => Reconcile::merge(Customer::create(['name' => 'a']), customerData()))->toThrow(ClassMismatch::class)
            ->and(fn () => Reconcile::merge(customerData(), Customer::create(['name' => 'a'])))->toThrow(ClassMismatch::class);
    });
});

describe('what it plans from', function () {
    it('plans from the stored records and leaves the passed ones alone', function () {
        [$keep, $other] = twoCustomers(other: ['phone' => '06']);
        $other->orders()->create(['status' => 'open']);
        $keep->phone = 'unsaved';
        $other->name = 'unsaved';
        [$keptAttributes, $otherAttributes] = [$keep->getAttributes(), $other->getAttributes()];
        $merge = Reconcile::merge($keep, $other);
        expect($merge->changes()->find('name')?->new)->toBe('b')
            ->and($merge->choice('phone'))->toBe(Choice::Take)
            ->and([$keep->getAttributes(), $other->getAttributes()])->toBe([$keptAttributes, $otherAttributes])
            ->and([$keep->getDirty(), $other->getDirty()])->toBe([['phone' => 'unsaved'], ['name' => 'unsaved']])
            ->and([$keep->getRelations(), $other->getRelations()])->toBe([[], []]);
    });

    it('finds a record whose key was changed but not saved', function () {
        [$keep, $other] = twoCustomers();
        $id = $other->id;
        $other->id = 99;
        expect(Reconcile::merge($keep, $other)->toArray()['other'])->toBe($id);
    });

    it('reads a record that a scope hides', function () {
        [$keep, $other] = Customer::create(['name' => 'a'])->orders()->createMany([['status' => 'a', 'archived' => true], ['status' => 'b', 'archived' => true]])->all();
        expect(Reconcile::merge($keep, $other)->picks())->toBe(['status' => 'keep']);
    });

    it('loads nothing the model always loads along', function () {
        Customer::create(['name' => 'a'])->orders()->createMany([['status' => 'a'], ['status' => 'b']]);
        [$keep, $other] = CountedOrder::query()->get()->all();
        DB::enableQueryLog();
        Reconcile::merge($keep, $other);
        expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'customers')))->toBeEmpty();
    });

    it('reads the records and their rows where they were written, not from a replica that lags', function () {
        [$keep, $other] = twoCustomers();
        $order = $other->orders()->create(['status' => 'open']);
        Reconcile::shape(Customer::class);
        $replica = new PDO('sqlite::memory:');
        foreach (DB::table('sqlite_master')->whereIn('name', ['customers', 'orders', 'customer_tag', 'addresses'])->pluck('sql') as $sql) {
            $replica->exec($sql);
        }
        DB::connection()->setReadPdo($replica);

        try {
            $preview = Reconcile::merge($keep, $other)->preview();
        } finally {
            DB::connection()->setReadPdo(null);
        }

        expect($preview->fieldChoices)->toBe(['name' => 'keep'])->and($preview->moving['orders'])->toBe([(string) $order->id]);
    });
});

describe('fingerprint', function () {
    it('changes with a field or a related row of either record', function (Closure $change) {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('tags')->relation('profile');
        [$keep, $other] = twoCustomers();
        $before = Reconcile::merge($keep, $other)->fingerprint();
        $change($keep, $other);
        expect(Reconcile::merge($keep, $other)->fingerprint())->not->toBe($before);
    })->with([
        'a field of the kept record' => [fn (Customer $keep) => $keep->update(['phone' => '06'])],
        'a field of the other record' => [fn (Customer $keep, Customer $other) => $other->update(['phone' => '06'])],
        'an empty value that was null' => [fn (Customer $keep, Customer $other) => $other->update(['phone' => ''])],
        'a row of the kept record' => [fn (Customer $keep) => $keep->orders()->create(['status' => 'open'])],
        'a row of the other record' => [fn (Customer $keep, Customer $other) => $other->orders()->create(['status' => 'open'])],
        'a pivot row' => [fn (Customer $keep, Customer $other) => $other->tags()->attach(Tag::create(['name' => 'x']))],
        'a has-one' => [fn (Customer $keep, Customer $other) => $other->profile()->create(['bio' => 'x'])],
    ]);

    it('stays the same when nothing the plan rests on changed', function () {
        [$keep, $other] = twoCustomers();
        $other->orders()->createMany([['status' => 'open'], ['status' => 'open']]);
        $merge = Reconcile::merge($keep, $other);
        $this->travel(1)->days();
        $other->touch();
        expect(Reconcile::merge($keep, $other)->fingerprint())->toBe($merge->fingerprint())
            ->and($merge->pick('name', Choice::Take)->fingerprint())->toBe($merge->fingerprint())
            ->and(Reconcile::merge($other, $keep)->fingerprint())->not->toBe($merge->fingerprint());
    });

    it('stays the same when the same rows come in another order', function () {
        [$keep, $other] = twoCustomers();
        $address = $other->addresses()->createMany([['line_1' => ' Side 2', 'city' => 'x'], ['line_1' => 'Main 1', 'city' => 'x']])[0];
        $fingerprint = Reconcile::merge($keep, $other)->fingerprint();
        $address->update(['line_1' => 'Side 2']);
        expect(Reconcile::merge($keep, $other)->fingerprint())->toBe($fingerprint);
    });

    it('stays the same when the database gives rows that sort the same in another order', function () {
        Schema::drop('addresses');
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id');
            $table->string('line_1')->collation('nocase');
            $table->string('city');
        });
        [$keep, $other] = twoCustomers();
        $keep->addresses()->createMany([['line_1' => 'main', 'city' => 'x'], ['line_1' => 'MAIN', 'city' => 'y']]);
        [$first, $second] = $other->addresses()->createMany([['line_1' => 'main', 'city' => 'x'], ['line_1' => 'MAIN', 'city' => 'y']])->all();
        $merge = Reconcile::merge($keep, $other);
        $first->update(['line_1' => 'MAIN', 'city' => 'y']);
        $second->update(['line_1' => 'main', 'city' => 'x']);
        expect($merge->preview()->paired['addresses'])->toHaveCount(2)
            ->and(Reconcile::merge($keep, $other)->fingerprint())->toBe($merge->fingerprint());
    });

    it('does not depend on how the passed records were filled', function () {
        [$keep, $other] = twoCustomers(['vip' => true, 'settings' => ['a' => 1]], ['vip' => true, 'born_on' => '2000-01-01']);
        $fingerprint = Reconcile::merge($keep, $other)->fingerprint();
        expect(Reconcile::merge($keep->fresh(), $other->fresh())->fingerprint())->toBe($fingerprint)
            ->and(Reconcile::merge(Customer::query()->findOrFail($keep->id, ['id']), $other->forceFill(['name' => 'unsaved']))->fingerprint())->toBe($fingerprint);
    });

    it('accepts any stored bytes and tells them apart', function (Closure $write) {
        config()->set('reconcile.type_defaults.text', false);
        [$keep, $other] = twoCustomers();
        $tag = Tag::create(['name' => 'x']);
        foreach ([$keep, $other] as $customer) {
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
            $customer->tags()->attach($tag);
        }
        $fingerprints = [];
        foreach (["\xff", "\xfe", '?', "\u{FFFD}", base64_encode("\xff"), bin2hex("\xff"), ''] as $bytes) {
            $write($other, $bytes);
            $fingerprints[] = Reconcile::merge($keep, $other)->fingerprint();
        }
        expect(array_unique($fingerprints))->toHaveCount(7);
    })->with([
        'in a field' => [fn (Customer $other, string $bytes) => DB::table('customers')->where('id', $other->id)->update(['phone' => $bytes])],
        'in the key of a row' => [fn (Customer $other, string $bytes) => DB::table('addresses')->where('customer_id', $other->id)->update(['line_1' => $bytes])],
        'in the key of a paired row' => [fn (Customer $other, string $bytes) => DB::table('addresses')->update(['line_1' => $bytes])],
        'in a field of a paired row' => [fn (Customer $other, string $bytes) => DB::table('addresses')->where('customer_id', $other->id)->update(['city' => $bytes])],
        'in a column of a paired pivot row' => [fn (Customer $other, string $bytes) => DB::table('customer_tag')->where('customer_id', $other->id)->update(['role' => $bytes])],
    ]);

    it('reads a paired row the same way twice, and sees it change', function (Closure $give, string $cast, mixed $value, mixed $changed) {
        [CastAddress::$cityCast, CastTag::$roleCast] = [$cast, $cast];
        Customer::$configure = fn (Reconciliation $r) => $r->relation('castAddresses', pairOn: ['line_1'])->relation('castTags');
        [$keep, $other] = twoCustomers();
        $tag = Tag::create(['name' => 'x']);
        $give($keep, $tag, $value);
        $give($other, $tag, $value);
        $fingerprint = Reconcile::merge($keep, $other)->fingerprint();
        $this->travel(1)->days();
        app()->forgetScopedInstances();
        expect(Reconcile::merge($keep, $other)->fingerprint())->toBe($fingerprint);
        $give($other, $tag, $changed);
        expect(Reconcile::merge($keep, $other)->fingerprint())->not->toBe($fingerprint);
    })->with([
        'has-many' => [fn (Customer $customer, Tag $tag, mixed $value) => $customer->castAddresses()->updateOrCreate(['line_1' => 'Main 1'], ['city' => $value])],
        'pivot' => [fn (Customer $customer, Tag $tag, mixed $value) => $customer->castTags()->syncWithoutDetaching([$tag->id => ['role' => $value]])],
    ])->with([
        'date' => ['date', '2026-01-01', '2026-01-02'],
        'datetime' => ['datetime', '2026-01-01 10:00:00', '2026-01-01 10:00:01'],
        'immutable datetime' => ['immutable_datetime', '2026-01-01 10:00:00', '2026-01-01 10:00:01'],
        'enum' => [Status::class, Status::Active, Status::Inactive],
        'decimal' => ['decimal:2', '1.10', '1.20'],
        'array' => ['array', ['a' => 1], ['a' => 2]],
        'object' => ['object', ['a' => 1], ['a' => 2]],
        'collection' => ['collection', ['a' => 1], ['a' => 2]],
        'array object' => [AsArrayObject::class, ['a' => 1], ['a' => 2]],
        'encrypted' => ['encrypted', 'x', 'y'],
        'encrypted array' => ['encrypted:array', ['a' => 1], ['a' => 2]],
        'encrypted array object' => [AsEncryptedArrayObject::class, ['a' => 1], ['a' => 2]],
        'encrypted collection' => [AsEncryptedCollection::class, ['a' => 1], ['a' => 2]],
    ]);
});

it('reads a binary column that the database gives as a stream', function () {
    $fingerprint = function (string $bytes): string {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);
        $vendor = (new Vendor)->setRawAttributes(['id' => 1, ...vendorRow('a', 'a'), 'email' => $stream], true);
        $snapshot = new Snapshot(Reconcile::shape(Vendor::class), [], $vendor);
        $result = (new Fingerprint(app(ModelDescriber::class), new Sameness))->of($vendor, $snapshot, $vendor, $snapshot);
        expect(stream_get_contents($stream))->toBe($bytes);

        return $result;
    };
    expect($fingerprint("\xff"))->not->toBe($fingerprint("\xfe"))->toBe($fingerprint("\xff"));
});

describe('a plan from an array', function () {
    it('round-trips through an array and keeps its picks', function () {
        [$keep, $other] = twoCustomers(other: ['phone' => '06']);
        $order = $other->orders()->create(['status' => 'open']);
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $data = Reconcile::merge($keep, $other)->pick('phone', Choice::Keep)->pick("orders[{$order->id}]", Choice::Leave)->pick('addresses[Main 1]', Choice::Delete)->toArray();
        $merge = ModelMerge::fromArray(json_decode(json_encode($data, JSON_THROW_ON_ERROR), true));
        expect(array_keys($data))->toBe(['class', 'connection', 'keep', 'other', 'fingerprint', 'picks'])
            ->and([$data['class'], $data['connection'], $data['keep'], $data['other']])->toBe([Customer::class, 'testing', $keep->id, $other->id])
            ->and($data['picks'])->toBe(['name' => 'keep', 'phone' => 'keep', "orders[{$order->id}]" => 'leave', 'addresses[Main 1]' => 'delete'])
            ->and($merge->picks())->toBe($data['picks'])
            ->and($merge->fingerprint())->toBe($data['fingerprint'])
            ->and($merge->toArray())->toBe($data);
    });

    it('reads the records back from the connection they were on', function (Closure $create) {
        useSecondDatabase();
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('tags')->relation('profile');
        [$keep, $other] = [$create(['name' => 'a']), $create(['name' => 'b', 'phone' => '06'])];
        $order = $other->orders()->create(['status' => 'open']);
        $tag = Tag::on('second')->create(['name' => 'x']);
        $keep->tags()->attach($tag, ['role' => 'buyer']);
        $other->tags()->attach($tag, ['role' => 'owner']);
        $profile = $other->profile()->create(['bio' => 'x']);
        $data = Reconcile::merge($keep, $other)->pick('phone', Choice::Keep)->pick("tags[{$tag->id}]", Choice::Delete)->toArray();
        $merge = ModelMerge::fromArray(json_decode(json_encode($data, JSON_THROW_ON_ERROR), true));
        expect($data['connection'])->toBe('second')
            ->and($merge->toArray())->toBe($data)
            ->and($merge->picks())->toBe(['name' => 'keep', 'phone' => 'keep', "orders[{$order->id}]" => 'take', "tags[{$tag->id}].role" => 'keep', 'profile' => 'take', "tags[{$tag->id}]" => 'delete'])
            ->and($merge->preview()->moving)->toBe(['orders' => [(string) $order->id], 'tags' => [], 'profile' => [(string) $profile->id]])
            ->and($merge->changes()->find('name')?->new)->toBe('b');
    })->with([
        'on()' => [fn (array $values) => Customer::on('second')->create($values)],
        'setConnection()' => [fn (array $values) => tap((new Customer($values))->setConnection('second'))->save()],
    ]);

    it('reads the records back from the same connection when another one is the default by then', function () {
        useSecondDatabase();
        $data = Reconcile::merge(...twoCustomers())->toArray();
        expect(DB::usingConnection('second', fn () => ModelMerge::fromArray($data)->toArray()))->toBe($data);
    });

    it('accepts a connection the app opened itself, without a line in the config', function () {
        useSecondDatabase();
        DB::connectUsing('tenant', ['driver' => 'sqlite', 'database' => ':memory:']);
        DB::connection('tenant')->setPdo(DB::connection('second')->getPdo())->setReadPdo(null);
        [$keep, $other] = [Customer::on('tenant')->create(['name' => 'a']), Customer::on('tenant')->create(['name' => 'b'])];
        $data = Reconcile::merge($keep, $other)->toArray();
        expect($data['connection'])->toBe('tenant')->and(ModelMerge::fromArray($data)->toArray())->toBe($data);
    });

    it('stops when the array points at another database that holds the same rows', function () {
        useSecondDatabase();
        [$keep, $other] = Customer::query()->get()->all();
        $other->orders()->create(['status' => 'open']);
        $rows = fn (string $connection, string $table): array => DB::connection($connection)->table($table)->get()->map(fn (stdClass $row): array => (array) $row)->all();
        foreach (['customers', 'orders'] as $table) {
            DB::connection('second')->table($table)->insert($rows('testing', $table));
            expect($rows('second', $table))->toBe($rows('testing', $table))->not->toBeEmpty();
        }
        $data = Reconcile::merge($keep, $other)->toArray();
        expect(fn () => ModelMerge::fromArray([...$data, 'connection' => 'second']))->toThrow(StaleMerge::class);
    });

    it('accepts a connection name with the suffix Laravel gives it', function (string $suffix) {
        $file = tempnam(sys_get_temp_dir(), 'reconcile');

        try {
            useSecondDatabase($file);
            [$keep, $other] = [Customer::on('second')->create(['name' => 'a']), Customer::on('second')->create(['name' => 'b'])];
            $data = Reconcile::merge($keep, $other)->toArray();
            $merge = ModelMerge::fromArray([...$data, 'connection' => 'second'.$suffix]);
        } finally {
            unlink($file);
        }

        expect($merge->fingerprint())->toBe($data['fingerprint']);
    })->with([
        'read' => '::read',
        'write' => '::write',
        'direct' => [fn () => method_exists(Connection::class, 'getDirectPdo') ? '::direct' : test()->markTestSkipped('This Laravel has no direct connections.')],
    ]);

    it('refuses a connection that is not configured, naming both records', function (string $connection) {
        [$keep, $other] = twoCustomers();
        $data = [...Reconcile::merge($keep, $other)->toArray(), 'connection' => $connection];
        expect(fn () => ModelMerge::fromArray($data))->toThrow(function (CannotMerge $e) use ($keep, $other, $connection) {
            expect($e->getMessage())->toContain(Customer::class." {$keep->id}", Customer::class." {$other->id}", "connection {$connection} is not configured");
        });
    })->with(['nowhere', 'testing.driver', 'testing.database']);

    it('keeps string keys under a custom name as they are', function () {
        Account::$configure = fn (Reconciliation $r) => $r->relation('entries')->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other] = [Account::create(['code' => '007', 'name' => 'a']), Account::create(['code' => str('7'), 'name' => 'b'])];
        $entry = $other->entries()->create(['amount' => 5]);
        $data = Reconcile::merge($keep, $other)->toArray();
        expect([$data['keep'], $data['other']])->toBe(['007', '7'])
            ->and(ModelMerge::fromArray($data)->preview()->moving['entries'])->toBe([(string) $entry->id]);
    });

    it('accepts whole-number keys that came back as text', function () {
        [$keep, $other] = twoCustomers();
        $data = Reconcile::merge($keep, $other)->toArray();
        expect(ModelMerge::fromArray([...$data, 'keep' => (string) $keep->id, 'other' => (string) $other->id])->toArray())->toBe($data);
    });

    it('stops on a stale plan before it reads the picks', function (Closure $change) {
        [$keep, $other] = twoCustomers(['name' => 'Jansen']);
        $order = $other->orders()->create(['status' => 'open']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $data = Reconcile::merge($keep, $other)->toArray();
        $change($other, $order);
        expect(fn () => ModelMerge::fromArray($data))->toThrow(function (StaleMerge $e) use ($keep, $other) {
            expect($e)->toBeInstanceOf(ReconcileException::class)
                ->and($e->getMessage())->toContain(Customer::class." {$keep->id}", Customer::class." {$other->id}")->not->toContain('Jansen');
        });
    })->with([
        'a changed field' => [fn (Customer $other) => $other->update(['phone' => '06'])],
        'a new row' => [fn (Customer $other) => $other->orders()->create(['status' => 'open'])],
        'a picked row that is gone' => [fn (Customer $other, Order $order) => $order->forceDelete()],
        'two rows that now share a key' => [fn (Customer $other) => $other->addresses()->create(['line_1' => 'Main 1 ', 'city' => 'x'])],
    ]);

    it('stops when a field of a paired row changed, on either record', function (Closure $change) {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('tags')->relation('addresses', pairOn: ['line_1'])->relation('profile');
        [$keep, $other] = twoCustomers();
        $tag = Tag::create(['name' => 'x']);
        foreach ([$keep, $other] as $customer) {
            $customer->tags()->attach($tag, ['role' => 'buyer']);
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'Utrecht']);
            $customer->profile()->create(['bio' => 'x']);
        }
        $data = Reconcile::merge($keep, $other)->pick('addresses[Main 1]', Choice::Delete)->toArray();
        expect(ModelMerge::fromArray($data)->toArray())->toBe($data);
        $change($keep, $other, $tag);
        expect(fn () => ModelMerge::fromArray($data))->toThrow(StaleMerge::class);
    })->with([
        'an address of the other record' => [fn (Customer $keep, Customer $other) => $other->addresses()->update(['city' => 'Gouda'])],
        'an address of the kept record' => [fn (Customer $keep) => $keep->addresses()->update(['city' => 'Gouda'])],
        'a pivot row of the other record' => [fn (Customer $keep, Customer $other, Tag $tag) => $other->tags()->updateExistingPivot($tag, ['role' => 'owner'])],
        'a pivot row of the kept record' => [fn (Customer $keep, Customer $other, Tag $tag) => $keep->tags()->updateExistingPivot($tag, ['role' => 'owner'])],
        'the has-one of the other record' => [fn (Customer $keep, Customer $other) => $other->profile()->update(['bio' => 'y'])],
        'the has-one of the kept record' => [fn (Customer $keep) => $keep->profile()->update(['bio' => 'y'])],
    ]);

    it('goes on when a field of a row that does not pair changed', function (Closure $change) {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('tags')->relation('addresses', pairOn: ['line_1'])->relation('profile')->relation('avatar');
        [$keep, $other] = twoCustomers();
        foreach ([$keep, $other] as $customer) {
            $customer->orders()->create(['status' => 'open']);
            $customer->tags()->attach(Tag::create(['name' => $customer->name]), ['role' => 'buyer']);
            $customer->addresses()->create(['line_1' => $customer->name, 'city' => 'Utrecht']);
        }
        $other->profile()->create(['bio' => 'x']);
        $keep->avatar()->create(['path' => 'x']);
        $data = Reconcile::merge($keep, $other)->toArray();
        $change($keep, $other);
        expect(ModelMerge::fromArray($data)->toArray())->toBe($data);
    })->with([
        'an order' => [fn (Customer $keep, Customer $other) => $other->orders()->update(['status' => 'paid'])],
        'an address' => [fn (Customer $keep, Customer $other) => $other->addresses()->update(['city' => 'Gouda'])],
        'a pivot row' => [fn (Customer $keep, Customer $other) => DB::table('customer_tag')->update(['role' => 'owner'])],
        'a has-one only the other record has' => [fn (Customer $keep, Customer $other) => $other->profile()->update(['bio' => 'y'])],
        'a has-one only the kept record has' => [fn (Customer $keep) => $keep->avatar()->update(['path' => 'y'])],
    ]);

    it('stops on a fingerprint of another plan, and on picks that do not fit', function () {
        $data = Reconcile::merge(...twoCustomers())->toArray();
        expect(fn () => ModelMerge::fromArray([...$data, 'fingerprint' => 'x', 'picks' => ['nope' => 'take']]))->toThrow(StaleMerge::class)
            ->and(fn () => ModelMerge::fromArray([...$data, 'picks' => ['nope' => 'take']]))->toThrow(InvalidPick::class, 'nope')
            ->and(fn () => ModelMerge::fromArray([...$data, 'picks' => ['name' => null]]))->toThrow(InvalidPick::class, 'name');
    });

    it('stops when the array points at another record that holds the same values', function () {
        [$keep, $other] = twoCustomers();
        $data = Reconcile::merge($keep, $other)->toArray();
        $twin = Customer::create(['name' => 'b']);
        expect(fn () => ModelMerge::fromArray([...$data, 'other' => $twin->id]))->toThrow(StaleMerge::class);
    });

    it('says a record was retired or is gone, rather than that the plan is stale', function (Closure $change, string $message) {
        [$keep, $other] = twoCustomers();
        $data = Reconcile::merge($keep, $other)->toArray();
        $change($keep, $other);
        expect(fn () => ModelMerge::fromArray($data))->toThrow(CannotMerge::class, $message);
    })->with([
        'retired' => [fn (Customer $keep, Customer $other) => $other->delete(), 'other record is already retired'],
        'other gone' => [fn (Customer $keep, Customer $other) => $other->forceDelete(), 'other record is not in the database'],
        'kept gone' => [fn (Customer $keep) => $keep->forceDelete(), 'kept record is not in the database'],
    ]);

    it('refuses an array that does not hold a plan', function (array $broken, string $message) {
        $data = Reconcile::merge(...twoCustomers())->toArray();
        expect(fn () => ModelMerge::fromArray([...$data, ...$broken]))->toThrow(CannotMerge::class, $message);
    })->with([
        'no class' => [['class' => null], 'class'],
        'class of another type' => [['class' => ['x']], 'class'],
        'unknown class' => [['class' => 'App\\Nope'], 'App\\Nope'],
        'not a model' => [['class' => stdClass::class], 'stdClass'],
        'abstract model' => [['class' => Model::class], Model::class],
        'no connection' => [['connection' => null], 'its connection is missing'],
        'connection of another type' => [['connection' => ['testing']], 'its connection is missing'],
        'empty connection' => [['connection' => ''], 'its connection is missing'],
        'no kept key' => [['keep' => null], 'its keep is missing'],
        'kept key of another type' => [['keep' => [1]], 'keep'],
        'other key of another type' => [['other' => 1.5], 'other'],
        'no fingerprint' => [['fingerprint' => null], 'fingerprint'],
        'fingerprint of another type' => [['fingerprint' => 5], 'fingerprint'],
        'no picks' => [['picks' => null], 'picks'],
        'picks of another type' => [['picks' => 'keep'], 'picks'],
        'another record twice' => [['keep' => 1, 'other' => 1], 'same'],
        'an unknown record' => [['other' => 999], 'other record is not in the database'],
    ]);

    it('refuses a key the column cannot hold before it looks for the record', function (string $entry, string $type, array $keys, int|string $broken) {
        Schema::drop('account_entries');
        Schema::drop('accounts');
        DB::statement("create table accounts (name varchar not null, code {$type} primary key, merged_into_id varchar)");
        Account::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        $data = Reconcile::merge(Account::create(['code' => $keys[0], 'name' => 'a']), Account::create(['code' => $keys[1], 'name' => 'b']))->toArray();
        expect(ModelMerge::fromArray($data)->toArray())->toBe($data);
        DB::enableQueryLog();
        expect(fn () => ModelMerge::fromArray([...$data, $entry => $broken]))->toThrow(function (CannotMerge $e) use ($entry) {
            expect($e->getMessage())->toBe('Cannot read a merge of '.Account::class." from this array: its {$entry} is not a key that the column can hold.");
        })->and(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'from "accounts"')))->toBeEmpty();
    })->with(['keep', 'other'])->with([
        'a word for a number' => ['integer', [1, 2], 'secret'],
        'nothing for a number' => ['integer', [1, 2], ''],
        'a number PHP cannot hold' => ['integer', [1, 2], '99999999999999999999999'],
        'a number the column cannot hold' => ['int4', [1, 2], 2147483648],
        'a word for a uuid' => ['uuid', ['0190b0c4-1111-7aaa-8aaa-000000000001', '0190b0c4-1111-7aaa-8aaa-000000000002'], 'secret'],
        'a NUL byte' => ['varchar', ['a', 'b'], "b\0secret"],
        'bytes that are not UTF-8' => ['varchar', ['a', 'b'], "secret\xff"],
    ]);

    it('reads the type of the key column on the connection of the plan', function () {
        useSecondDatabase();
        Schema::drop('account_entries');
        Schema::drop('accounts');
        DB::statement('create table accounts (code integer primary key, name varchar not null, merged_into_id integer)');
        Schema::connection('second')->drop('account_entries');
        Schema::connection('second')->drop('accounts');
        DB::connection('second')->statement('create table accounts (code varchar primary key, name varchar not null, merged_into_id varchar)');
        Account::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        $data = Reconcile::merge(Account::on('second')->create(['code' => 'a', 'name' => 'a']), Account::on('second')->create(['code' => 'b', 'name' => 'b']))->toArray();
        expect(ModelMerge::fromArray($data)->toArray())->toBe($data);
    });

    it('names the class once it is known', function (string $entry) {
        $data = Reconcile::merge(...twoCustomers())->toArray();
        unset($data[$entry]);
        expect(fn () => ModelMerge::fromArray($data))
            ->toThrow(CannotMerge::class, 'Cannot read a merge of '.Customer::class." from this array: its {$entry} is missing or of the wrong type.");
    })->with(['connection', 'keep', 'other', 'fingerprint', 'picks']);

    it('names the entry that is missing', function () {
        expect(fn () => ModelMerge::fromArray([]))->toThrow(CannotMerge::class, 'class')
            ->and(fn () => ModelMerge::fromArray(['class' => Customer::class]))->toThrow(CannotMerge::class, 'its connection is missing')
            ->and(fn () => ModelMerge::fromArray(['class' => Customer::class, 'connection' => 'testing']))->toThrow(CannotMerge::class, 'its keep is missing');
    });
});
