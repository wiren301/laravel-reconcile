<?php

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Eloquent\ModelMerge;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Shared;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\DuplicateKey;
use IonDonos\Reconcile\Exceptions\MergeBlocked;
use IonDonos\Reconcile\Exceptions\StaleMerge;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Profile;

/**
 * Two customers with a has-many and a morph-many relation, both to orders.
 *
 * @return array{Customer, Customer}
 */
function orderingCustomers(Closure $configure): array
{
    Schema::table('orders', function (Blueprint $table) {
        $table->nullableMorphs('owner');
        $table->unsignedBigInteger('customer_id')->nullable()->change();
    });
    Customer::resolveRelationUsing('owned', fn (Customer $customer) => $customer->morphMany(Order::class, 'owner'));
    Customer::$configure = $configure;

    return [Customer::create(['name' => 'a']), Customer::create(['name' => 'a'])];
}

function orderOf(Customer $customer, string $relation, string $status, bool $isTrashed = false): Order
{
    return $customer->{$relation}()->create(['status' => $status, 'deleted_at' => $isTrashed ? '2026-01-01 00:00:00' : null]);
}

/**
 * @return list<string>
 */
function pathsOf(ModelMerge $merge): array
{
    return array_keys($merge->picks());
}

dataset('lists', ['has-many' => ['orders'], 'morph-many' => ['owned']]);

describe('a live and a soft-deleted row', function () {
    it('never pair, so the kept record gets the live one', function (string $relation, Shared $shared) {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation($relation, ['status'], $shared));
        $kept = orderOf($keep, $relation, 'open', isTrashed: true);
        $live = orderOf($other, $relation, 'open');
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        expect($preview->paired[$relation])->toBe([])->and($preview->moving[$relation])->toBe(['open'])->and(pathsOf($merge))->toContain("{$relation}[open]");

        $merge->apply();
        expect($keep->{$relation}()->pluck('id')->all())->toBe([$live->id])->and($kept->fresh()->trashed())->toBeTrue();
    })->with('lists')->with(['left' => [Shared::Leave], 'deleted' => [Shared::Delete]]);

    it('never pair the other way round either, so a soft-deleted row moves as it is', function (string $relation) {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation($relation, ['status'], Shared::Delete));
        $live = orderOf($keep, $relation, 'open');
        $trashed = orderOf($other, $relation, 'open', isTrashed: true);
        $merge = Reconcile::merge($keep, $other);
        expect($merge->preview()->paired[$relation])->toBe([])->and(pathsOf($merge))->toContain("{$relation}:trashed[open]");

        $result = $merge->apply();
        expect($result->moved[$relation])->toBe([(string) $trashed->id])->and($keep->{$relation}()->pluck('id')->all())->toBe([$live->id])
            ->and(DB::table('orders')->where('id', $trashed->id)->value('deleted_at'))->toBe('2026-01-01 00:00:00');
    })->with('lists');

    it('are two rows when one record has both', function (string $relation) {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation($relation, ['status']));
        foreach ([$keep, $other] as $customer) {
            orderOf($customer, $relation, 'open', isTrashed: true);
            $live[] = orderOf($customer, $relation, 'open');
        }
        $merge = Reconcile::merge($keep, $other);
        expect(pathsOf($merge))->toBe(["{$relation}:trashed[open]", "{$relation}[open]"])
            ->and(array_column($merge->preview()->paired[$relation], 'key'))->toBe(['open (trashed)', 'open']);

        $merge = ModelMerge::fromArray(json_decode((string) json_encode($merge->pick("{$relation}[open]", Choice::Delete)->toArray()), true));
        expect($merge->picks())->toBe(["{$relation}:trashed[open]" => 'leave', "{$relation}[open]" => 'delete']);
        $result = $merge->apply();
        expect($result->deleted[$relation])->toBe([(string) $live[1]->id])->and($live[1]->fresh()->trashed())->toBeTrue()
            ->and($keep->{$relation}()->pluck('id')->all())->toBe([$live[0]->id]);
    })->with('lists');

    it('keep paths of their own, whatever is in the columns they pair on', function () {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status']));
        $statuses = ['x', 'x (trashed)', ':trashed[x]', 'trashed', 'x]:trashed[x', ''];
        foreach ($statuses as $status) {
            orderOf($other, 'orders', $status);
            orderOf($other, 'orders', $status, isTrashed: true);
        }
        $merge = Reconcile::merge($keep, $other);
        expect(pathsOf($merge))->toHaveCount(12)->toContain(...array_map(fn (string $status): string => "orders[{$status}]", $statuses))
            ->and(array_keys(array_filter($merge->pick('orders:trashed[x]', Choice::Leave)->picks(), fn (string $pick): bool => $pick === 'leave')))->toBe(['orders:trashed[x]'])
            ->and(array_unique(array_map(fn ($change): string => $change->path(), $merge->changes()->all())))->toHaveCount(12);
    });

    it('still clash with a second one of their own kind in one record', function () {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status']));
        orderOf($keep, 'orders', 'open');
        orderOf($keep, 'orders', 'open', isTrashed: true);
        orderOf($keep, 'orders', 'open', isTrashed: true);
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(DuplicateKey::class, 'open (trashed)');
    });

    it('are added and removed in a plain diff, with the fields of a pair under its own path', function () {
        [$a, $b] = orderingCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status']));
        orderOf($a, 'orders', 'open', isTrashed: true);
        orderOf($b, 'orders', 'open');
        orderOf($a, 'orders', 'paid', isTrashed: true);
        orderOf($b, 'orders', 'paid', isTrashed: true)->update(['archived' => true]);
        $changes = array_map(fn (array $change): string => "{$change['kind']} {$change['path']}", Reconcile::diff($a, $b)->toArray());
        expect($changes)->toBe(['removed orders:trashed[open]', 'changed orders:trashed[paid].archived', 'added orders[open]']);
    });

    it('clash when a unique index takes them for the same', function () {
        Schema::table('orders', fn (Blueprint $table) => $table->unique(['customer_id', 'status']));
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status']));
        orderOf($keep, 'orders', 'open', isTrashed: true);
        $row = orderOf($other, 'orders', 'open');
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['unique_clash orders(customer_id,status) 1'])
            ->and($merge->preview()->conflicts[0]->detail)->toContain("row {$row->id} of orders", 'a live and a soft-deleted row never pair')->not->toContain('or pair the relation');
        expectNothingWritten($merge, MergeBlocked::class);
        expect(conflictsIn($merge->pick('orders[open]', Choice::Leave)->preview()))->toBe([]);
    });

    it('make a plan stale when one of them is deleted or restored after it', function (bool $wasTrashed) {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status'], Shared::Delete));
        orderOf($keep, 'orders', 'open');
        $row = orderOf($other, 'orders', 'open', $wasTrashed);
        $merge = Reconcile::merge($keep, $other);
        $wasTrashed ? $row->restore() : $row->delete();
        expectNothingWritten($merge, StaleMerge::class);
    })->with(['deleted' => [false], 'restored' => [true]]);

    it('go by the column the model has for it', function () {
        Schema::table('orders', fn (Blueprint $table) => $table->timestamp('removed_at')->nullable());
        $model = new class extends Order
        {
            const DELETED_AT = 'removed_at';

            protected $table = 'orders';
        };
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('removable', ['status']));
        Customer::resolveRelationUsing('removable', fn (Customer $customer) => $customer->hasMany($model::class, 'customer_id'));
        $keep->removable()->create(['status' => 'open', 'removed_at' => '2026-01-01 00:00:00']);
        $other->removable()->create(['status' => 'open']);
        $keep->removable()->create(['status' => 'paid']);
        $other->removable()->create(['status' => 'paid', 'deleted_at' => '2026-01-01 00:00:00']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->moving['removable'])->toBe(['open'])->and(array_column($preview->paired['removable'], 'key'))->toBe(['paid']);
    });

    it('keep the path of their primary key when the relation pairs on nothing else', function () {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('orders'));
        $ids = [orderOf($other, 'orders', 'open')->id, orderOf($other, 'orders', 'open', isTrashed: true)->id];
        expect(pathsOf(Reconcile::merge($keep, $other)))->toBe(["orders[{$ids[0]}]", "orders[{$ids[1]}]"]);
    });
});

describe('a has-one', function () {
    beforeEach(function () {
        Customer::resolveRelationUsing('card', fn (Customer $customer) => $customer->hasOne(Order::class));
        Customer::resolveRelationUsing('badge', fn (Customer $customer) => $customer->morphOne(Order::class, 'owner'));
    });

    it('stops when the kept row is soft-deleted and the other one is live', function (string $relation, string $column, Shared $shared, ?Choice $pick) {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation($relation, shared: $shared));
        $kept = orderOf($keep, $relation, 'a', isTrashed: true);
        $live = orderOf($other, $relation, 'b');
        $merge = Reconcile::merge($keep, $other);
        $merge = $pick === null ? $merge : $merge->pick($relation, $pick);
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(["kept_row_trashed orders({$column}) 1"])
            ->and($preview->conflicts[0]->detail)->toContain($relation, Customer::class." {$keep->id}", Customer::class." {$other->id}", 'soft-deleted', 'Restore or remove');
        expectNothingWritten($merge, MergeBlocked::class);

        $kept->forceDelete();
        Reconcile::merge($keep, $other)->apply();
        expect($keep->{$relation}()->sole()->id)->toBe($live->id);
    })->with(['has-one' => ['card', 'customer_id'], 'morph-one' => ['badge', 'owner_id']])->with([
        'left' => [Shared::Leave, null],
        'deleted' => [Shared::Delete, null],
        'picked to leave' => [Shared::Delete, Choice::Leave],
        'picked for deletion' => [Shared::Leave, Choice::Delete],
    ]);

    it('merges once the kept row is restored', function () {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('card'));
        $kept = orderOf($keep, 'card', 'a', isTrashed: true);
        orderOf($other, 'card', 'b');
        $merge = Reconcile::merge($keep, $other);
        $kept->restore();
        $merge->apply();
        expect($keep->card()->sole()->id)->toBe($kept->id);
    });

    it('stops when the kept row is deleted after the plan was made', function () {
        [$keep, $other] = orderingCustomers(fn (Reconciliation $r) => $r->relation('card'));
        $kept = orderOf($keep, 'card', 'a');
        orderOf($other, 'card', 'b');
        $merge = Reconcile::merge($keep, $other);
        $kept->delete();
        expectNothingWritten($merge, MergeBlocked::class, 'card');
    });

    it('goes on with every other combination', function (?bool $kept, ?bool $other) {
        [$a, $b] = orderingCustomers(fn (Reconciliation $r) => $r->relation('card', shared: Shared::Delete));
        $rows = array_map(fn (Customer $customer, ?bool $isTrashed): ?Order => $isTrashed === null ? null : orderOf($customer, 'card', 'x', $isTrashed), [$a, $b], [$kept, $other]);
        $merge = Reconcile::merge($a, $b);
        expect(conflictsIn($merge->preview()))->toBe([]);
        $merge->apply();
        expect(Order::withoutGlobalScopes()->where('customer_id', $a->id)->pluck('id')->all())->toBe([($rows[0] ?? $rows[1])->id]);
    })->with([
        'both live' => [false, false], 'both trashed' => [true, true], 'the other one trashed' => [false, true],
        'only a trashed one to move' => [null, true], 'only a live one to move' => [null, false], 'only a trashed one kept' => [true, null],
    ]);
});

it('names the column when a model soft-deletes and its table cannot', function () {
    $model = new class extends Profile
    {
        use SoftDeletes;

        protected $table = 'profiles';
    };
    Customer::resolveRelationUsing('profiles', fn (Customer $customer) => $customer->hasMany($model::class, 'customer_id'));
    Customer::$configure = fn (Reconciliation $r) => $r->relation('profiles');
    expect(fn () => Reconcile::diff(...array_map(fn (string $name) => Customer::create(['name' => $name]), ['a', 'b'])))
        ->toThrow(CannotDescribe::class, 'profiles has no column deleted_at');
});
