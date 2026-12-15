<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Eloquent\ModelMerge;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Eloquent\Shared;
use IonDonos\Reconcile\Exceptions\MergeBlocked;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Address;
use IonDonos\Reconcile\Tests\Fixtures\Models\Comment;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Label;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Parcel;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;

/**
 * Two customers who share the address Main 1, of which a merge deletes the other one's. An order can point at an address.
 *
 * @return array{Customer, Customer, Address, Address}
 */
function sharedAddresses(string $onDelete = 'cascade', ?Closure $configure = null): array
{
    pointAtAddresses('orders', $onDelete);
    Customer::$configure = $configure ?? fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', ['line_1'], Shared::Delete);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $address = fn (Customer $customer): Address => $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);

    return [$keep, $other, $address($keep), $address($other)];
}

function pointAtAddresses(string $table, string $onDelete, string $column = 'address_id'): void
{
    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreignId($column)->nullable()->constrained('addresses')->onDelete($onDelete));
}

/**
 * Three customers, of whom the first two have a pair of prefs. Nothing makes the key of a pref unique.
 *
 * @param  list<array{int, string, string}>  $prefs  whose it is, its name, which is the key, and the label that they pair on
 * @return array{Customer, Customer}
 */
function customersWithSharedKeys(array $prefs, bool $isSoft = false): array
{
    Schema::create('prefs', function (Blueprint $table) {
        $table->foreignId('customer_id')->constrained();
        $table->string('name')->collation('nocase');
        $table->string('label');
        $table->softDeletes();
    });
    $hard = new class extends Model
    {
        public $incrementing = false;

        public $timestamps = false;

        protected $table = 'prefs';

        protected $primaryKey = 'name';

        protected $keyType = 'string';
    };
    $soft = new class extends Model
    {
        use SoftDeletes;

        public $incrementing = false;

        public $timestamps = false;

        protected $table = 'prefs';

        protected $primaryKey = 'name';

        protected $keyType = 'string';
    };
    $class = $isSoft ? $soft::class : $hard::class;
    Customer::resolveRelationUsing('prefs', fn (Customer $customer) => $customer->hasMany($class, 'customer_id'));
    Customer::$configure = fn (Reconciliation $r) => $r->relation('prefs', ['label'], Shared::Delete);
    $customers = array_map(fn (string $name): Customer => Customer::create(['name' => $name]), ['a', 'b', 'c']);

    foreach ($prefs as [$whose, $name, $label]) {
        DB::table('prefs')->insert(['customer_id' => $customers[$whose]->id, 'name' => $name, 'label' => $label]);
    }

    return [$customers[0], $customers[1]];
}

dataset('on delete', [
    'cascade' => ['cascade', 'delete_cascades'],
    'set null' => ['set null', 'delete_nullifies'],
    'restrict' => ['restrict', 'delete_blocked'],
    'no action' => ['no action', 'delete_blocked'],
]);

describe('rows that point at a related row the merge deletes', function () {
    it('stops the merge when they move', function (string $onDelete, string $kind) {
        [$keep, $other, , $address] = sharedAddresses($onDelete);
        $other->orders()->createMany([['status' => 'a', 'address_id' => $address->id], ['status' => 'b', 'address_id' => $address->id]]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(["{$kind} orders(address_id) 2"]);
        expectNothingWritten($merge, MergeBlocked::class, 'orders', 'address_id', "row {$address->id} of addresses", Customer::class." {$other->id}", 'Pick leave');

        $result = $merge->pick('addresses[Main 1]', Choice::Leave)->apply();
        expect(DB::table('orders')->where(['customer_id' => $keep->id, 'address_id' => $address->id])->count())->toBe(2)
            ->and($result->deleted['addresses'])->toBe([]);
    })->with('on delete');

    it('stops the merge whoever they belong to', function (Closure $give, string $conflict) {
        [$keep, $other, $kept, $address] = sharedAddresses();
        Schema::create('visits', function (Blueprint $table) {
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('address_id')->constrained()->cascadeOnDelete();
        });
        Customer::resolveRelationUsing('visited', fn (Customer $customer) => $customer->belongsToMany(Address::class, 'visits'));
        $give($keep, $address, $kept);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([$conflict]);
        expectNothingWritten($merge, MergeBlocked::class);
    })->with([
        'the kept record' => [fn (Customer $keep, Address $address) => $keep->orders()->create(['status' => 'a', 'address_id' => $address->id]), 'delete_cascades orders(address_id) 1'],
        'the kept record, in a pivot table that no relation names' => [fn (Customer $keep, Address $address) => $keep->visited()->attach($address), 'delete_cascades visits(address_id) 1'],
        'the kept record, in a pivot table with a relation' => [function (Customer $keep, Address $address, Address $kept) {
            Customer::$configure = fn (Reconciliation $r) => $r->relation('visited')->relation('orders')->relation('addresses', ['line_1'], Shared::Delete);
            $keep->visited()->attach([$address->id, $kept->id]);
        }, 'delete_cascades visits(address_id) 1'],
        'someone else' => [fn (Customer $keep, Address $address) => Customer::create(['name' => 'c'])->orders()->create(['status' => 'a', 'address_id' => $address->id]), 'delete_cascades orders(address_id) 1'],
    ]);

    it('finds them behind every kind of relation', function (string $relation, ?array $pairOn, Closure $give, string $table, string $column) {
        Schema::create('enrolments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('tag_id')->constrained();
        });
        Schema::create('hanging', function (Blueprint $blueprint) use ($table, $column) {
            $blueprint->id();
            $blueprint->foreignId('row_id')->references($column)->on($table)->cascadeOnDelete();
        });
        Customer::resolveRelationUsing('courses', fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'enrolments'));
        Customer::$configure = fn (Reconciliation $r) => $r->relation($relation, $pairOn, Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        array_map($give, [$keep, $other]);
        [$kept, $deleted] = DB::table($table)->orderBy($column)->pluck($column)->all();
        DB::table('hanging')->insert([['row_id' => $kept], ['row_id' => $deleted], ['row_id' => $deleted]]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades hanging(row_id) 2']);
        expectNothingWritten($merge, MergeBlocked::class, "relation {$relation}", 'Pick leave');

        DB::table('hanging')->where('row_id', $deleted)->delete();
        $merge->apply();
        expect(DB::table('hanging')->count())->toBe(1)->and(DB::table($table)->pluck($column)->all())->toBe([$kept]);
    })->with([
        'has-many' => ['addresses', ['line_1'], fn (Customer $c) => $c->addresses()->create(['line_1' => 'x', 'city' => 'x']), 'addresses', 'id'],
        'has-one' => ['profile', null, fn (Customer $c) => $c->profile()->create(['bio' => 'x']), 'profiles', 'id'],
        'morph-many' => ['comments', ['body'], fn (Customer $c) => $c->comments()->create(['body' => 'x']), 'comments', 'id'],
        'morph-one' => ['avatar', null, fn (Customer $c) => $c->avatar()->create(['path' => 'x']), 'avatars', 'id'],
        'a pivot with an id of its own' => ['courses', null, fn (Customer $c) => $c->courses()->attach(Tag::query()->first() ?? Tag::create(['name' => 'x'])), 'enrolments', 'id'],
    ]);

    it('looks behind a pivot row of its own morph type only', function () {
        Schema::table('labelables', fn (Blueprint $table) => $table->string('code')->nullable()->unique());
        Schema::create('hanging', function (Blueprint $table) {
            $table->string('code');
            $table->foreign('code')->references('code')->on('labelables')->cascadeOnDelete();
        });
        Customer::$configure = fn (Reconciliation $r) => $r->relation('labels', shared: Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $label = Label::create(['name' => 'x']);
        $row = fn (string $type, int $id, string $code): bool => DB::table('labelables')->insert(['label_id' => $label->id, 'labelable_type' => $type, 'labelable_id' => $id, 'code' => $code]);
        $row(Customer::class, $keep->id, 'kept');
        $row(Customer::class, $other->id, 'other');
        $row(Vendor::class, $other->id, 'vendor');
        DB::table('hanging')->insert([['code' => 'kept'], ['code' => 'vendor']]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
        DB::table('hanging')->insert(['code' => 'other']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_cascades hanging(code) 1']);
    });

    it('goes by string keys, and by another column than the key', function (bool $hasStringKeys, string $column) {
        $add = twoLinks(isPivot: false, hasStringKeys: $hasStringKeys);
        Schema::table('parcels', fn (Blueprint $table) => $table->unique(['label', 'owner_id']));
        Schema::create('scans', function (Blueprint $table) use ($hasStringKeys) {
            $hasStringKeys ? $table->string('parcel_code')->nullable() : $table->integer('parcel_code')->nullable();
            $table->string('parcel_label')->nullable();
            $table->unsignedBigInteger('parcel_owner')->nullable();
            $table->foreign('parcel_code')->references('code')->on('parcels')->cascadeOnDelete();
            $table->foreign(['parcel_label', 'parcel_owner'])->references(['label', 'owner_id'])->on('parcels')->cascadeOnDelete();
        });
        Customer::$configure = fn (Reconciliation $r) => $r->relation('owned', ['label'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $add($keep->id, null, 1);
        $add($other->id, null, 2);
        $row = DB::table('parcels')->where('owner_id', $other->id)->sole();
        DB::table('scans')->insert($column === 'parcel_code' ? ['parcel_code' => $row->code] : ['parcel_label' => 'x', 'parcel_owner' => $other->id]);
        // A foreign key with a null in it points at nothing.
        DB::table('scans')->insert(['parcel_label' => 'x']);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(["delete_cascades scans({$column}) 1"]);
        expectNothingWritten($merge, MergeBlocked::class);
    })->with(['integer keys' => [false], 'string keys' => [true]])->with(['the key' => ['parcel_code'], 'two other columns' => ['parcel_label,parcel_owner']]);

    // MySQL takes the number 100 for the text 100A as well, and PostgreSQL doesn't compare a text with a number at all.
    it('asks for a string key as text, also when it is digits only', function (bool $isPivot) {
        twoLinks($isPivot, hasStringKeys: true);
        [$table, $key] = $isPivot ? ['customer_parcel', 'parcel_code'] : ['parcels', 'code'];
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedInteger('line')->nullable()->unique());
        Schema::create('scans', fn (Blueprint $blueprint) => $blueprint->unsignedInteger('line'));
        Schema::table('customers', fn (Blueprint $blueprint) => $blueprint->unsignedInteger('line')->nullable());
        foreach (['scans', 'customers'] as $name) {
            Schema::table($name, fn (Blueprint $blueprint) => $blueprint->foreign('line')->references('line')->on($table)->cascadeOnDelete());
        }
        Customer::$configure = fn (Reconciliation $r) => $r->relation('owned', $isPivot ? null : ['label'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        if ($isPivot) {
            DB::table('parcels')->insert([['code' => '100', 'label' => 'x'], ['code' => '100A', 'label' => 'x']]);
        }
        $add = fn (Customer $customer, string $code, string $label, int $line) => DB::table($table)
            ->insert([$key => $code, 'owner_id' => $customer->id, 'line' => $line, ...$isPivot ? [] : ['label' => $label]]);
        $add($keep, $isPivot ? '100' : '99', 'x', 1);
        $add($other, '100', 'x', 2);
        $add($other, '100A', 'y', 3);
        DB::table('customers')->update(['line' => 1]);
        DB::table('scans')->insert(['line' => 3]);
        $bindings = [];
        DB::listen(function ($query) use (&$bindings) {
            $bindings = [...$bindings, ...$query->bindings];
        });

        $merge = Reconcile::merge($keep->refresh(), $other->refresh());
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and($merge->apply()->deleted['owned'])->toBe(['100'])
            ->and($bindings)->toContain('100')->not->toContain(100);
    })->with(['child rows' => [false], 'pivot rows' => [true]]);

    it('counts past the first 500 rows that are deleted', function () {
        [$keep, $other] = sharedAddresses();
        foreach ([$keep, $other] as $customer) {
            foreach (array_chunk(range(1, 520), 100) as $numbers) {
                DB::table('addresses')->insert(array_map(fn (int $n): array => ['customer_id' => $customer->id, 'line_1' => "Side {$n}", 'city' => 'x'], $numbers));
            }
        }
        $rows = $other->addresses()->orderBy('id')->pluck('id');
        foreach ([$rows->first(), $rows->last()] as $id) {
            $other->orders()->create(['status' => 'a', 'address_id' => $id]);
        }
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_cascades orders(address_id) 2']);
    });

    it('names a few of the rows that are deleted, not all', function () {
        [$keep, $other] = sharedAddresses();
        foreach (range(1, 7) as $n) {
            $keep->addresses()->create(['line_1' => "Side {$n}", 'city' => 'x']);
            $row = $other->addresses()->create(['line_1' => "Side {$n}", 'city' => 'x']);
            $other->orders()->createMany([['status' => 'a', 'address_id' => $row->id], ['status' => 'b', 'address_id' => $row->id]]);
        }
        $conflict = Reconcile::merge($keep, $other)->preview()->conflicts[0];
        expect($conflict->count)->toBe(14)->and(preg_match_all('/row \d+ of addresses/', $conflict->detail))->toBe(5)->and($conflict->detail)->toContain(' and more')->not->toContain('Side');
    });

    it('finds them in a table that Laravel cannot name', function () {
        [$keep, $other] = prefixedVendors(fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id')->relation('contacts', ['name'], Shared::Delete));
        DB::connection('prefixed')->statement('create table contact_files (id integer primary key, contact_id integer references px_vendor_contacts (id) on delete cascade)');
        [, $row] = array_map(fn (Vendor $vendor) => $vendor->contacts()->create(['name' => 'Jan']), [$keep, $other]);
        DB::connection('prefixed')->statement('insert into contact_files (contact_id) values (?)', [$row->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_cascades "contact_files"(contact_id) 1']);
    });

    it('stays a conflict when the link is ignored', function () {
        [$keep, $other, , $address] = sharedAddresses(configure: fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', ['line_1'], Shared::Delete)->ignoreLink('orders', 'address_id'));
        $other->orders()->create(['status' => 'a', 'address_id' => $address->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_cascades orders(address_id) 1']);
    });

    it('stops a plan that comes from an array, and one whose row is only picked for deletion', function () {
        [$keep, $other, , $address] = sharedAddresses(configure: fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', ['line_1']));
        $other->orders()->create(['status' => 'a', 'address_id' => $address->id]);
        $merge = Reconcile::merge($keep, $other);
        expect($merge->preview()->isBlocked())->toBeFalse();
        $merge = ModelMerge::fromArray(json_decode((string) json_encode($merge->pick('addresses[Main 1]', Choice::Delete)->toArray()), true));
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades orders(address_id) 1']);
        expectNothingWritten($merge, MergeBlocked::class);
    });

    it('sees one that was added after the plan was made', function () {
        [$keep, $other, , $address] = sharedAddresses();
        $merge = Reconcile::merge($keep, $other);
        expect($merge->preview()->isBlocked())->toBeFalse();
        Customer::create(['name' => 'c'])->orders()->create(['status' => 'a', 'address_id' => $address->id]);
        expectNothingWritten($merge, MergeBlocked::class);
    });
});

describe('rows that are only soft-deleted', function () {
    it('keep what points at them', function () {
        Schema::create('order_lines', fn (Blueprint $table) => $table->foreignId('order_id')->constrained()->cascadeOnDelete());
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders', ['status'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $keep->orders()->create(['status' => 'x']);
        $order = $other->orders()->create(['status' => 'x']);
        DB::table('order_lines')->insert(['order_id' => $order->id]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([]);
        $merge->apply();
        expect($order->fresh()->trashed())->toBeTrue()->and(DB::table('order_lines')->count())->toBe(1);
    });

    it('still point at a row that is really deleted', function () {
        [$keep, $other, , $address] = sharedAddresses(configure: fn (Reconciliation $r) => $r->relation('orders', ['status'], Shared::Delete)->relation('addresses', ['line_1'], Shared::Delete));
        $keep->orders()->create(['status' => 'x']);
        $other->orders()->create(['status' => 'x', 'address_id' => $address->id]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades orders(address_id) 1']);
        expectNothingWritten($merge, MergeBlocked::class);
    });
});

describe('the two records themselves', function () {
    it('stops when a taken field would point at a row that is deleted', function (string $onDelete, string $kind) {
        [$keep, $other, , $address] = sharedAddresses();
        pointAtAddresses('customers', $onDelete, 'default_address_id');
        $other->update(['default_address_id' => $address->id]);
        $merge = Reconcile::merge($keep, $other);
        // The retired record stays in the table, so it is one of them.
        expect(conflictsIn($merge->preview()))->toBe(["{$kind} customers(default_address_id) 2"])
            ->and(conflictsIn($merge->pick('default_address_id', Choice::Keep)->preview()))->toBe(["{$kind} customers(default_address_id) 1"]);
        expectNothingWritten($merge, MergeBlocked::class);

        $merge->pick('addresses[Main 1]', Choice::Leave)->apply();
        expect($keep->fresh()->default_address_id)->toBe($address->id);
    })->with('on delete');

    it('goes by the value that the kept record has after the picks', function () {
        [$keep, $other, $kept, $address] = sharedAddresses();
        pointAtAddresses('customers', 'set null', 'default_address_id');
        $keep->update(['default_address_id' => $address->id]);
        $other->update(['default_address_id' => $kept->id]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['delete_nullifies customers(default_address_id) 1']);
        $merge = $merge->pick('default_address_id', Choice::Take);
        expect(conflictsIn($merge->preview()))->toBe([]);
        $merge->apply();
        expect($keep->fresh()->default_address_id)->toBe($kept->id);
    });

    it('does not count a value that moves away from the retired record', function () {
        [$keep, $other, , $address] = sharedAddresses();
        pointAtAddresses('customers', 'set null', 'default_address_id');
        Schema::table('customers', fn (Blueprint $table) => $table->unique(['default_address_id']));
        $other->update(['default_address_id' => $address->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_nullifies customers(default_address_id) 1']);
    });

    it('counts a record that is deleted after its rows only when that would stop the delete', function (string $onDelete, array $conflicts) {
        [$keep, $other, , $address] = sharedAddresses(configure: fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('addresses', ['line_1'], Shared::Delete));
        pointAtAddresses('customers', $onDelete, 'default_address_id');
        $other->update(['default_address_id' => $address->id]);
        $merge = Reconcile::merge($keep, $other)->pick('default_address_id', Choice::Keep);
        expect(conflictsIn($merge->preview()))->toBe($conflicts);

        if ($conflicts === []) {
            $merge->apply();
            expect(Customer::withTrashed()->pluck('id')->all())->toBe([$keep->id])->and(Address::query()->count())->toBe(1);
        } else {
            expectNothingWritten($merge, MergeBlocked::class, 'default_address_id');
        }
    })->with([
        'set null' => ['set null', []],
        'cascade' => ['cascade', ['delete_cascades customers(default_address_id) 1']],
        'restrict' => ['restrict', ['delete_blocked customers(default_address_id) 1']],
    ]);
});

describe('rows that the same merge deletes as well', function () {
    it('deletes both, in an order the foreign key accepts', function (string $onDelete, bool $isPivot, bool $turned) {
        pointAtAddresses($isPivot ? 'customer_tag' : 'comments', $onDelete);
        $relations = [['addresses', ['line_1']], $isPivot ? ['tags', null] : ['comments', ['body']]];
        [$keep, $other, $kept, $address] = sharedAddresses(configure: function (Reconciliation $r) use ($relations, $turned) {
            foreach ($turned ? array_reverse($relations) : $relations as [$name, $pairOn]) {
                $r->relation($name, $pairOn, Shared::Delete);
            }
        });
        $tag = Tag::create(['name' => 'x']);
        foreach ([[$keep, $kept], [$other, $address]] as [$customer, $own]) {
            $isPivot ? $customer->tags()->attach($tag, ['address_id' => $own->id]) : $customer->comments()->create(['body' => 'x', 'address_id' => $own->id]);
        }
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([]);
        $result = $merge->apply();
        $table = DB::table($isPivot ? 'customer_tag' : 'comments');
        expect($table->pluck('address_id')->all())->toBe([$kept->id])->and(Address::query()->pluck('id')->all())->toBe([$kept->id])
            ->and($result->deleted['addresses'])->toBe([(string) $address->id])->and($result->deleted[$relations[1][0]])->toHaveCount(1);
    })->with([['cascade'], ['set null'], ['restrict']])->with(['child rows' => [false], 'pivot rows' => [true]])->with('naming order');

    it('counts the others that point at the same row', function () {
        pointAtAddresses('comments', 'cascade');
        Customer::resolveRelationUsing('remarks', fn (Customer $customer) => $customer->morphMany(Comment::class, 'commentable'));
        // Both relations hold the same comments, so a deleted one must not be left out twice.
        [$keep, $other, , $address] = sharedAddresses(configure: fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)
            ->relation('comments', ['body'], Shared::Delete)->relation('remarks', ['body'], Shared::Delete));
        $keep->comments()->create(['body' => 'x']);
        $other->comments()->create(['body' => 'x', 'address_id' => $address->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
        Customer::create(['name' => 'c'])->comments()->create(['body' => 'x', 'address_id' => $address->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_cascades comments(address_id) 1']);
    });

    it('deletes rows of one table that point at each other, the last one first', function (string $onDelete, bool $turned) {
        Schema::table('comments', fn (Blueprint $table) => $table->foreignId('parent_id')->nullable()->constrained('comments')->onDelete($onDelete));
        Customer::$configure = fn (Reconciliation $r) => $r->relation('comments', ['body'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $bodies = $turned ? ['reply to reply', 'reply', 'comment'] : ['comment', 'reply', 'reply to reply'];
        foreach ([$keep, $other] as $customer) {
            $rows = array_combine($bodies, array_map(fn (string $body) => $customer->comments()->create(['body' => $body]), $bodies));
            $rows['reply']->update(['parent_id' => $rows['comment']->id]);
            $rows['reply to reply']->update(['parent_id' => $rows['reply']->id]);
        }
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([]);
        $result = $merge->apply();
        expect($other->comments()->count())->toBe(0)->and($keep->comments()->whereNotNull('parent_id')->count())->toBe(2)->and($result->deleted['comments'])->toHaveCount(3);

        $late = Customer::create(['name' => 'c']);
        $parent = $late->comments()->create(['body' => 'comment']);
        $late->comments()->create(['body' => 'a reply that moves', 'parent_id' => $parent->id]);
        expect(conflictsIn(Reconcile::merge($keep, $late)->preview())[0] ?? null)->toEndWith('comments(parent_id) 1');
    })->with([['cascade'], ['set null'], ['restrict']])->with(['the first row on top' => [false], 'the last row on top' => [true]]);

    it('deletes a row that points at itself', function (string $onDelete) {
        Schema::table('comments', fn (Blueprint $table) => $table->foreignId('parent_id')->nullable()->constrained('comments')->onDelete($onDelete));
        Customer::$configure = fn (Reconciliation $r) => $r->relation('comments', ['body'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $keep->comments()->create(['body' => 'x']);
        $comment = $other->comments()->create(['body' => 'x']);
        $comment->update(['parent_id' => $comment->id]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([])->and($merge->apply()->deleted['comments'])->toBe([(string) $comment->id])
            ->and(Comment::query()->count())->toBe(1);
    })->with([['cascade'], ['set null'], ['restrict'], ['no action']]);

    it('stops when rows point at each other in a circle, unless their links are only emptied', function (string $onDelete, array $conflicts) {
        Schema::table('comments', fn (Blueprint $table) => $table->foreignId('parent_id')->nullable()->constrained('comments')->onDelete($onDelete));
        Customer::$configure = fn (Reconciliation $r) => $r->relation('comments', ['body'], Shared::Delete);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $keep->comments()->createMany([['body' => 'x'], ['body' => 'y']]);
        [$x, $y] = $other->comments()->createMany([['body' => 'x'], ['body' => 'y']])->all();
        $x->update(['parent_id' => $y->id]);
        $y->update(['parent_id' => $x->id]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe($conflicts);
        $conflicts === [] ? expect($merge->apply()->deleted['comments'])->toHaveCount(2) : expectNothingWritten($merge, MergeBlocked::class);
    })->with([
        'cascade' => ['cascade', ['delete_cascades comments(parent_id) 2']],
        'restrict' => ['restrict', ['delete_blocked comments(parent_id) 2']],
        'set null' => ['set null', []],
    ]);
});

it('does not count a moving row whose link moves along with it', function () {
    Schema::table('addresses', fn (Blueprint $table) => $table->integer('number')->default(1));
    Schema::table('addresses', fn (Blueprint $table) => $table->unique(['customer_id', 'number']));
    Schema::create('parcels', function (Blueprint $table) {
        $table->id('code');
        $table->unsignedBigInteger('owner_id');
        $table->integer('number')->nullable();
        $table->foreign(['owner_id', 'number'])->references(['customer_id', 'number'])->on('addresses')->cascadeOnDelete();
    });
    Customer::resolveRelationUsing('parcels', fn (Customer $customer) => $customer->hasMany(Parcel::class, 'owner_id'));
    Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('parcels');
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    array_map(fn (Customer $customer) => $customer->addresses()->create(['line_1' => 'x', 'city' => 'x']), [$keep, $other]);
    DB::table('parcels')->insert(['code' => 71, 'owner_id' => $other->id, 'number' => 1]);
    $merge = Reconcile::merge($keep, $other);
    expect(conflictsIn($merge->preview()))->toBe([])
        ->and(conflictsIn($merge->pick('parcels[71]', Choice::Leave)->preview()))->toBe(['delete_cascades parcels(owner_id,number) 1']);
    $merge->apply();
    expect(DB::table('parcels')->value('owner_id'))->toBe($keep->id);
});

describe('a row that only points at a deleted one once it has moved', function () {
    /**
     * Parcels point at an address by its partner, with the same columns that the relations `parcels` and `sent` go by.
     *
     * @param  array<string, string>  $link  column of a parcel to column of an address
     * @param  list<array<string, int>>  $addresses  by customer 1, 2 and 3, where that of customer 2 is deleted
     */
    function parcelsByPartner(array $link, array $addresses, string $onDelete = 'cascade', ?Closure $configure = null): void
    {
        Schema::table('addresses', function (Blueprint $table) use ($link) {
            foreach (array_diff($link, ['customer_id']) as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
        });
        Schema::table('addresses', fn (Blueprint $table) => $table->unique(array_values($link), 'address_link'));
        Schema::create('parcels', function (Blueprint $table) use ($link, $onDelete) {
            $table->id('code');
            foreach (array_keys($link) as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->foreign(array_keys($link))->references(array_values($link))->on('addresses')->onDelete($onDelete);
        });
        Customer::resolveRelationUsing('parcels', fn (Customer $customer) => $customer->hasMany(Parcel::class, 'owner_id'));
        Customer::resolveRelationUsing('sent', fn (Customer $customer) => $customer->hasMany(Parcel::class, 'giver_id'));
        Customer::$configure = $configure ?? fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('parcels');
        $customers = array_map(fn (string $name): Customer => Customer::create(['name' => $name]), ['a', 'b', 'c']);
        foreach ($addresses as $customer => $columns) {
            $customers[$customer]->addresses()->create(['line_1' => 'x', 'city' => 'x'])->forceFill($columns)->save();
        }
    }

    it('stops the merge, and moves when the address may stay', function (string $onDelete, string $kind) {
        parcelsByPartner(['owner_id' => 'partner_id'], [['partner_id' => 3], ['partner_id' => 1], ['partner_id' => 2]], $onDelete);
        DB::table('parcels')->insert([['code' => 71, 'owner_id' => 2], ['code' => 72, 'owner_id' => 2], ['code' => 73, 'owner_id' => 3]]);
        $merge = Reconcile::merge(Customer::find(1), Customer::find(2));
        expect(conflictsIn($merge->preview()))->toBe(["{$kind} parcels(owner_id) 2"]);
        expectNothingWritten($merge, MergeBlocked::class, 'parcels', 'owner_id', 'row 2 of addresses', Customer::class.' 2', 'once the merge has moved them', 'Pick leave');

        expect($merge->pick('addresses[x]', Choice::Leave)->apply()->moved['parcels'])->toBe(['71', '72'])
            ->and(DB::table('parcels')->where('owner_id', 1)->pluck('code')->all())->toBe([71, 72]);
    })->with('on delete');

    it('does not count one that stays', function () {
        parcelsByPartner(['owner_id' => 'partner_id'], [['partner_id' => 3], ['partner_id' => 1], ['partner_id' => 2]]);
        DB::table('parcels')->insert([['code' => 71, 'owner_id' => 2], ['code' => 72, 'owner_id' => 2]]);
        $merge = Reconcile::merge(Customer::find(1), Customer::find(2))->pick('parcels[71]', Choice::Leave);
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades parcels(owner_id) 1']);
        $merge = $merge->pick('parcels[72]', Choice::Leave);
        expect(conflictsIn($merge->preview()))->toBe([])->and($merge->apply()->moved['parcels'])->toBe([])
            ->and(DB::table('parcels')->where('owner_id', 2)->count())->toBe(2);
    });

    it('goes by the other columns of the foreign key as they are', function () {
        parcelsByPartner(['owner_id' => 'partner_id', 'number' => 'number'], [['partner_id' => 1, 'number' => 5], ['partner_id' => 1, 'number' => 6], ['partner_id' => 2, 'number' => 6]]);
        Customer::find(3)->addresses()->create(['line_1' => 'y', 'city' => 'x'])->forceFill(['partner_id' => 2, 'number' => 5])->save();
        DB::table('parcels')->insert([['code' => 71, 'owner_id' => 2, 'number' => 5], ['code' => 72, 'owner_id' => 2, 'number' => null], ['code' => 73, 'owner_id' => 2, 'number' => 6]]);
        expect(conflictsIn(Reconcile::merge(Customer::find(1), Customer::find(2))->preview()))->toBe(['delete_cascades parcels(owner_id,number) 1']);
        DB::table('parcels')->where('code', 73)->delete();
        $merge = Reconcile::merge(Customer::find(1), Customer::find(2));
        expect(conflictsIn($merge->preview()))->toBe([])->and($merge->apply()->moved['parcels'])->toBe(['71', '72'])
            ->and(DB::table('parcels')->where('owner_id', 1)->count())->toBe(2);
    });

    it('goes by every column that moves, and by those only', function (array $deleted, array $leave, array $conflicts) {
        $both = fn (int $partner, int $giver): array => ['partner_id' => $partner, 'giver_id' => $giver];
        parcelsByPartner(['owner_id' => 'partner_id', 'giver_id' => 'giver_id'], [$both(3, 3), $both(...$deleted), $both(2, 2)],
            configure: fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('parcels')->relation('sent'));
        DB::table('parcels')->insert(['code' => 71, 'owner_id' => 2, 'giver_id' => 2]);
        $merge = Reconcile::merge(Customer::find(1), Customer::find(2))->withPicks(array_fill_keys($leave, 'leave'));
        expect(conflictsIn($merge->preview()))->toBe($conflicts);
    })->with([
        'both move' => [[1, 1], [], ['delete_cascades parcels(owner_id,giver_id) 1']],
        'both move, past it' => [[1, 2], [], []],
        'the first moves' => [[1, 2], ['sent[71]'], ['delete_cascades parcels(owner_id,giver_id) 1']],
        'the second moves' => [[2, 1], ['parcels[71]'], ['delete_cascades parcels(owner_id,giver_id) 1']],
        'the second moves, past it' => [[1, 1], ['parcels[71]'], []],
    ]);

    it('finds it in a pivot table', function () {
        Schema::table('addresses', fn (Blueprint $table) => $table->unsignedBigInteger('partner_id')->nullable()->unique());
        Schema::create('visits', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->constrained('addresses', 'partner_id')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained();
        });
        Customer::resolveRelationUsing('visited', fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'visits'));
        Customer::$configure = fn (Reconciliation $r) => $r->relation('visited')->relation('addresses', ['line_1'], Shared::Delete);
        $customers = array_map(fn (string $name): Customer => Customer::create(['name' => $name]), ['a', 'b', 'c']);
        foreach ([3, 1, 2] as $customer => $partner) {
            $customers[$customer]->addresses()->create(['line_1' => 'x', 'city' => 'x'])->forceFill(['partner_id' => $partner])->save();
        }
        $customers[1]->visited()->attach(Tag::create(['name' => 'x']));
        $merge = Reconcile::merge($customers[0], $customers[1]);
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades visits(customer_id) 1']);
        expectNothingWritten($merge, MergeBlocked::class, 'visits');
    });

    it('is locked when it is counted', function () {
        showLocks();
        parcelsByPartner(['owner_id' => 'partner_id'], [['partner_id' => 3], ['partner_id' => 1], ['partner_id' => 2]]);
        DB::table('parcels')->insert(['code' => 71, 'owner_id' => 2]);
        $counted = preg_grep('/"parcels".*"addresses"/', queriesInside(Reconcile::merge(Customer::find(1), Customer::find(2))));
        expect($counted)->toHaveCount(4)->and(substr_count(implode(' ', $counted), 'for update'))->toBe(8);
    });
});

it('locks the rows it counts', function () {
    showLocks();
    [$keep, $other, , $address] = sharedAddresses(configure: fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('comments', ['body'], Shared::Delete));
    pointAtAddresses('comments', 'cascade');
    pointAtAddresses('customers', 'cascade', 'default_address_id');
    foreach ([$keep, $other] as $customer) {
        $customer->comments()->create(['body' => 'x']);
    }
    $other->update(['default_address_id' => $address->id]);
    $other->comments()->update(['address_id' => $address->id]);
    $merge = Reconcile::merge($keep, $other);
    DB::enableQueryLog();
    $merge->preview();
    $preview = array_column(DB::getQueryLog(), 'query');
    $selects = array_values(preg_grep('/^select/', queriesInside($merge)));
    expect(preg_grep('/for update/', $preview))->toBe([])->and(array_values(preg_grep('#/\* for update \*/#', $selects, PREG_GREP_INVERT)))->toBe([])
        ->and(preg_grep('/"orders".*"addresses"/', $selects))->not->toBe([])->and(preg_grep('/"comments".*"addresses"/', $selects))->not->toBe([])
        ->and(preg_grep('/"customers".*"addresses"/', $selects))->not->toBe([])
        ->and(substr_count(implode(' ', preg_grep('/"orders".*"addresses"/', $selects)), 'for update'))->toBe(2 * count(preg_grep('/"orders".*"addresses"/', $selects)));
});

describe('a paired row whose key is not unique', function () {
    it('stops the merge when deleting it would delete other rows', function (array $prefs, int $count, bool $isSoft) {
        [$keep, $other] = customersWithSharedKeys([[1, 'x', 'paired'], ...$prefs], $isSoft);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(["delete_takes_others prefs(name) {$count}"]);
        expectNothingWritten($merge, MergeBlocked::class, 'the relation prefs', Customer::class." {$other->id}", 'row x of prefs', 'name', 'Pick leave');
    })->with([
        'one of the kept record' => [[[0, 'x', 'paired']], 1],
        'one of a third record' => [[[0, 'k', 'paired'], [2, 'x', 'paired']], 1],
        'one of each' => [[[0, 'x', 'paired'], [2, 'x', 'paired']], 2],
        'one that moves' => [[[0, 'k', 'paired'], [1, 'x', 'moves']], 1],
        'one that is paired as well' => [[[0, 'k', 'paired'], [0, 'l', 'also paired'], [1, 'x', 'also paired']], 1],
        'one that the database takes for the same' => [[[0, 'X', 'paired']], 1],
    ])->with(['for good' => [false], 'softly' => [true]]);

    it('names only the rows that it is about', function () {
        [$keep, $other] = customersWithSharedKeys([[0, 'k', '1'], [0, 'x', '2'], [1, 'fine', '1'], [1, 'x', '2']]);
        expect(Reconcile::merge($keep, $other)->preview()->conflicts[0]->detail)->toContain('row x of prefs')->not->toContain('row fine of prefs');
    });

    it('merges when the row is left', function () {
        [$keep, $other] = customersWithSharedKeys([[0, 'x', 'paired'], [1, 'x', 'paired'], [2, 'x', 'paired']]);
        $result = Reconcile::merge($keep, $other)->pick('prefs[paired]', Choice::Leave)->apply();
        expect(DB::table('prefs')->count())->toBe(3)->and($result->deleted)->toBe(['prefs' => []]);
    });

    it('stops when another row gets the key after the plan was made', function () {
        [$keep, $other] = customersWithSharedKeys([[0, 'k', 'paired'], [1, 'x', 'paired']]);
        $merge = Reconcile::merge($keep, $other);
        DB::table('prefs')->insert(['customer_id' => $keep->id + 2, 'name' => 'x', 'label' => 'new']);
        expectNothingWritten($merge, MergeBlocked::class, 'the relation prefs');
    });
});
