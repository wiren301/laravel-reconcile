<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Eloquent\MergePreview;
use IonDonos\Reconcile\Eloquent\Note;
use IonDonos\Reconcile\Eloquent\NoteKind;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Shared;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Address;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Member;

/**
 * @return list<string>
 */
function rowsBelow(MergePreview $preview): array
{
    return array_map(
        fn (Note $note): string => sprintf('%s(%s) %d', $note->table, implode(', ', $note->columns), $note->count),
        array_values(array_filter($preview->notes, fn (Note $note): bool => $note->kind === NoteKind::RowsBelow)),
    );
}

/**
 * Two customers who share the address Main 1, and a table of deliveries that point at an address.
 *
 * @return array{Customer, Customer, Address, Address}
 */
function customersWithDeliveries(?Closure $configure = null): array
{
    Schema::create('deliveries', function (Blueprint $table) {
        $table->id();
        $table->foreignId('address_id')->constrained();
    });
    Customer::$configure = $configure ?? fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', ['line_1']);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $address = fn (Customer $customer): Address => $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);

    return [$keep, $other, $address($keep), $address($other)];
}

function deliverTo(Address ...$addresses): void
{
    DB::table('deliveries')->insert(array_map(fn (Address $address): array => ['address_id' => $address->id], $addresses));
}

describe('rows below a row that stays behind', function () {
    it('notes them without stopping the merge', function () {
        [$keep, $other, $kept, $address] = customersWithDeliveries();
        deliverTo($address, $address, $kept);
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        expect(rowsBelow($preview))->toBe(['deliveries(address_id) 2'])->and($preview->isBlocked())->toBeFalse();

        $merge->apply();
        expect(DB::table('deliveries')->where('address_id', $address->id)->count())->toBe(2)
            ->and($address->fresh()?->customer_id)->toBe($other->id);
    });

    it('says which rows they hang under and what to do, without a value', function () {
        [$keep, $other, , $address] = customersWithDeliveries();
        deliverTo($address);
        $keep->addresses()->create(['line_1' => 'Side 2', 'city' => 'x']);
        $empty = $other->addresses()->create(['line_1' => 'Side 2', 'city' => 'x']);
        $note = Reconcile::merge($keep, $other)->preview()->notes[0];
        expect($note->detail)->toContain('deliveries', 'address_id', "row {$address->id} of addresses", Customer::class." {$other->id}", 'merge each pair')->not->toContain('Main 1')->not->toContain("row {$empty->id} of")
            ->and($note->toArray())->toBe(['kind' => 'rows_below', 'table' => 'deliveries', 'columns' => ['address_id'], 'count' => 1, 'detail' => $note->detail]);
    });

    it('notes them under a row you leave, not under one that moves', function () {
        [$keep, $other] = customersWithDeliveries();
        $address = $other->addresses()->create(['line_1' => 'Side 2', 'city' => 'x']);
        deliverTo($address);
        $merge = Reconcile::merge($keep, $other);
        expect(rowsBelow($merge->preview()))->toBe([])
            ->and(rowsBelow($merge->pick('addresses[Side 2]', Choice::Leave)->preview()))->toBe(['deliveries(address_id) 1']);
    });

    it('notes them under a pair that is only soft-deleted', function () {
        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
        });
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders', ['status'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $keep->orders()->create(['status' => 'open']);
        DB::table('order_lines')->insert(['order_id' => $other->orders()->create(['status' => 'open'])->id]);
        expect(rowsBelow(Reconcile::merge($keep, $other)->preview()))->toBe(['order_lines(order_id) 1']);
    });

    it('leaves them to the conflict when the row above is deleted', function () {
        [$keep, $other, , $address] = customersWithDeliveries(fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete));
        deliverTo($address);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(rowsBelow($preview))->toBe([])->and(conflictsIn($preview))->toBe(['delete_blocked deliveries(address_id) 1']);
    });

    it('leaves out rows that belong to a record through a relation of their own', function () {
        [$keep, $other, , $address] = customersWithDeliveries();
        Schema::table('orders', fn (Blueprint $table) => $table->foreignId('address_id')->nullable()->constrained());

        foreach ([$keep, $other, Customer::create(['name' => 'c'])] as $customer) {
            $customer->orders()->create(['status' => 'open', 'address_id' => $address->id]);
        }

        expect(rowsBelow(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('counts rows that a relation of their own holds for another type, or for nobody', function () {
        [$keep, $other, , $address] = customersWithDeliveries(fn (Reconciliation $r) => $r->relation('addresses', ['line_1'])->relation('remarks'));
        Schema::create('remarks', function (Blueprint $table) {
            $table->id();
            $table->nullableMorphs('remarkable');
            $table->foreignId('address_id')->constrained();
        });
        $remark = new class extends Model
        {
            protected $table = 'remarks';
        };
        Customer::resolveRelationUsing('remarks', fn (Customer $customer) => $customer->morphMany($remark::class, 'remarkable'));
        DB::table('remarks')->insert([
            ['remarkable_type' => Customer::class, 'remarkable_id' => $other->id, 'address_id' => $address->id],
            ['remarkable_type' => 'post', 'remarkable_id' => $other->id, 'address_id' => $address->id],
            ['remarkable_type' => null, 'remarkable_id' => null, 'address_id' => $address->id],
            ['remarkable_type' => null, 'remarkable_id' => $other->id, 'address_id' => $address->id],
        ]);
        expect(rowsBelow(Reconcile::merge($keep, $other)->preview()))->toBe(['remarks(address_id) 3']);
    });

    it('leaves out the two records themselves, above and below', function () {
        [$keep, $other, , $address] = customersWithDeliveries();
        Schema::table('customers', fn (Blueprint $table) => $table->foreignId('address_id')->nullable()->constrained());
        $keep->update(['address_id' => $address->id]);
        $other->update(['address_id' => $address->id]);
        expect(rowsBelow(Reconcile::merge($keep, $other)->preview()))->toBe([]);

        [$child, $parent] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals'));
        $child->update(['referrer_id' => $parent->id, 'region' => 'north']);
        $child->seats()->create(['region' => 'north']);
        $merge = Reconcile::merge($child, $parent)->pick("referrals[{$child->id}]", Choice::Leave);
        expect($merge->preview()->staying['referrals'])->toHaveCount(1)->and(rowsBelow($merge->preview()))->toBe([]);
    });

    it('goes by every column of a foreign key', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals'));
        $referral = Member::create(['name' => 'c', 'region' => 'north', 'referrer_id' => $other->id]);
        $referral->seats()->createMany([['region' => 'north'], ['region' => null]]);
        Member::create(['name' => 'd', 'region' => 'north'])->seats()->create(['region' => 'north']);
        $preview = Reconcile::merge($keep, $other)->pick("referrals[{$referral->id}]", Choice::Leave)->preview();
        expect(rowsBelow($preview))->toBe(['member_seats(region, member_id) 1']);
    });

    it('comes before the links without rows', function () {
        [$keep, $other, , $address] = customersWithDeliveries();
        deliverTo($address);
        $kinds = array_map(fn (Note $note): string => $note->kind->value, Reconcile::merge($keep, $other)->preview()->notes);
        expect($kinds[0])->toBe('rows_below')->and(array_unique(array_slice($kinds, 1)))->toBe(['empty_link']);
    });

    it('is not asked for again while the merge holds its locks', function () {
        [$keep, $other, , $address] = customersWithDeliveries();
        deliverTo($address);
        $merge = Reconcile::merge($keep, $other);
        DB::enableQueryLog();
        $merge->apply();
        expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'from "deliveries"')))->toBeEmpty();
    });
});
