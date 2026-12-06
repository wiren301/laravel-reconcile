<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Eloquent\Conflict;
use IonDonos\Reconcile\Eloquent\ConflictKind;
use IonDonos\Reconcile\Eloquent\MergePreview;
use IonDonos\Reconcile\Eloquent\Note;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Eloquent\Shared;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Address;
use IonDonos\Reconcile\Tests\Fixtures\Models\Badge;
use IonDonos\Reconcile\Tests\Fixtures\Models\CastTag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Comment;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Game;
use IonDonos\Reconcile\Tests\Fixtures\Models\Invoice;
use IonDonos\Reconcile\Tests\Fixtures\Models\Label;
use IonDonos\Reconcile\Tests\Fixtures\Models\Member;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Parcel;
use IonDonos\Reconcile\Tests\Fixtures\Models\Post;
use IonDonos\Reconcile\Tests\Fixtures\Models\Profile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Seat;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Topic;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;
use IonDonos\Reconcile\Tests\Fixtures\Models\VendorNote;
use IonDonos\Reconcile\Tests\Fixtures\Models\Video;
use IonDonos\Reconcile\Tests\Fixtures\Priority;

/**
 * Each conflict as "kind table(columns) count".
 *
 * @return list<string>
 */
function conflictsIn(MergePreview $preview): array
{
    return array_map(fn (Conflict $conflict): string => sprintf(
        '%s %s(%s) %d', $conflict->kind->value, $conflict->table, implode(',', $conflict->columns), $conflict->count,
    ), $preview->conflicts);
}

/**
 * @return list<string>
 */
function notesIn(MergePreview $preview): array
{
    return array_map(fn (Note $note): string => "{$note->table}.{$note->column}", $preview->notes);
}

/**
 * @return array{Customer, Customer}
 */
function customerPair(?Closure $configure = null): array
{
    Customer::$configure = $configure;

    return [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
}

/**
 * Two vendors with a nullable parent_id that has no foreign key.
 *
 * @return array{Vendor, Vendor}
 */
function vendorFamily(Closure $configure): array
{
    Schema::table('vendors', function (Blueprint $table) {
        $table->unsignedBigInteger('parent_id')->nullable();
        $table->string('parent_type')->nullable();
    });
    Vendor::resolveRelationUsing('children', fn (Vendor $vendor) => $vendor->hasMany(Vendor::class, 'parent_id'));
    Vendor::resolveRelationUsing('child', fn (Vendor $vendor) => $vendor->hasOne(Vendor::class, 'parent_id'));
    Vendor::resolveRelationUsing('wards', fn (Vendor $vendor) => $vendor->morphMany(Vendor::class, 'parent'));
    Vendor::$configure = fn (Reconciliation $r) => $configure($r->retire(Retire::Mark, 'merged_into_id'));

    return [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
}

describe('unknown links', function () {
    it('stops on a link with rows that no relation covers, and notes one without rows', function () {
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        expect(Reconcile::merge($keep, $other)->preview()->notes)->toContainEqual(new Note('invoices', 'customer_id'));
        Invoice::create(['customer_id' => $other->id]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->isBlocked())->toBeTrue()
            ->and($preview->conflicts[0]->kind)->toBe(ConflictKind::UnknownLink)
            ->and($preview->conflicts[0]->count)->toBe(1);
    });

    it('accepts an ignored link', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->ignoreLink('invoices', 'customer_id');
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        Invoice::create(['customer_id' => $other->id]);
        expect(Reconcile::merge($keep, $other)->preview()->isBlocked())->toBeFalse();
    });

    it('names no link that a relation covers or the model ignores', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->relation('tags')->relation('profile')->ignoreLink('main.invoices', 'customer_id'));
        $other->orders()->create(['status' => 'open']);
        $other->tags()->attach(Tag::create(['name' => 'x']));
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(notesIn($preview))->toBe(['addresses.customer_id'])->and(conflictsIn($preview))->toBe([]);
    });

    it('says where the rows are and what to do about them', function () {
        [$keep, $other] = customerPair();
        $keep->invoices()->create();
        $other->invoices()->createMany([[], []]);
        $conflict = Reconcile::merge($keep, $other)->preview()->conflicts[0];
        expect([$conflict->table, $conflict->columns, $conflict->count])->toBe(['invoices', ['customer_id'], 2])
            ->and($conflict->detail)->toContain(Customer::class." {$other->id}", "ignoreLink('invoices', 'customer_id')");
    });

    it('counts rows that a scope or a soft delete hides', function () {
        [$keep, $other] = customerPair();
        [$hidden, $deleted] = $other->orders()->createMany([['status' => 'open', 'archived' => true], ['status' => 'open']])->all();
        $deleted->delete();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link orders(customer_id) 2']);
    });

    it('covers one of two foreign keys from the same table, not both', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('homeGames'));
        $third = Member::create(['name' => 'c']);
        Game::create(['home_id' => $other->id, 'away_id' => $third->id, 'played_on' => '2026-01-01']);
        expect(notesIn(Reconcile::merge($keep, $other)->preview()))->toContain('games.away_id')->not->toContain('games.home_id');
        Game::create(['home_id' => $third->id, 'away_id' => $other->id, 'played_on' => '2026-01-01']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link games(away_id) 1']);
    });

    it('matches a foreign key to another column than the primary key on that column', function () {
        [$keep, $other] = twoMembers(other: ['code' => 'NL-7']);
        // A member whose code is the other record's id: a lookup by id would find this badge.
        Member::create(['name' => 'c', 'code' => (string) $other->id]);
        Badge::create(['member_code' => (string) $other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('code', Choice::Keep)->preview()))->toBe([]);
        Badge::create(['member_code' => 'NL-7']);
        $preview = Reconcile::merge($keep, $other)->pick('code', Choice::Keep)->preview();
        expect(conflictsIn($preview))->toBe(['unknown_link member_badges(member_code) 1'])
            ->and($preview->conflicts[0]->detail)->not->toContain('NL-7');
    });

    it('finds no rows behind a column the other record has empty', function () {
        [$keep, $other] = twoMembers();
        Badge::create(['member_code' => null]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe([])->and(notesIn($preview))->toContain('member_badges.member_code');
    });

    it('matches a foreign key over several columns on all of them', function () {
        [$keep, $other] = twoMembers(keep: ['region' => 'south'], other: ['region' => 'north']);
        Seat::create(['member_id' => $keep->id, 'region' => 'south']);
        // With a null in it the key points at nothing, whatever its other column holds.
        Seat::create(['member_id' => $other->id, 'region' => null]);
        expect(notesIn(Reconcile::merge($keep, $other)->preview()))->toContain('member_seats.member_id');
        Seat::create(['member_id' => $other->id, 'region' => 'north']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link member_seats(region,member_id) 1']);
    });

    it('goes by the column that holds the key when a foreign key has several', function (Closure $configure) {
        [$keep, $other] = twoMembers($configure, ['region' => 'north'], ['region' => 'north']);
        Seat::create(['member_id' => $other->id, 'region' => 'north']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe([])->and(notesIn($preview))->not->toContain('member_seats.member_id');
    })->with([
        'ignored' => [fn (Reconciliation $r) => $r->ignoreLink('member_seats', 'member_id')],
        'named' => [fn (Reconciliation $r) => $r->relation('seats')],
    ]);

    it('finds a foreign key that leaves out the column it points at', function () {
        DB::statement('create table member_logs (id integer primary key, member_id integer references members)');
        [$keep, $other] = twoMembers();
        DB::table('member_logs')->insert(['member_id' => $other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link member_logs(member_id) 1']);
    });

    it('takes a relation on the same connection under another name for what it is', function () {
        $file = tempnam(sys_get_temp_dir(), 'reconcile');
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => true]);
        $migration = dirname(__DIR__, 2).'/database/migrations/2026_12_14_000000_create_fixture_tables.php';
        DB::usingConnection('second', fn () => (require $migration)->up());
        Customer::resolveRelationUsing('fixedInvoices', fn (Customer $customer) => new HasMany(
            (new Invoice)->setConnection('second')->newQuery(), $customer, 'invoices.customer_id', 'id',
        ));
        Customer::$configure = fn (Reconciliation $r) => $r->relation('fixedInvoices');
        // The one suffix a record keeps once it is read again; Laravel 12 doesn't have it.
        $name = method_exists(Connection::class, 'getDirectPdo') ? 'second::direct' : 'second::write';
        [$keep, $other] = [(new Customer)->setConnection($name), (new Customer)->setConnection($name)];
        $keep->fill(['name' => 'a'])->save();
        $other->fill(['name' => 'b'])->save();
        (new Invoice)->setConnection('second')->fill(['customer_id' => $other->id])->save();

        try {
            $preview = Reconcile::merge($keep, $other)->preview();
        } finally {
            unlink($file);
        }

        expect(conflictsIn($preview))->toBe([])->and($preview->moving['fixedInvoices'])->toHaveCount(1);
    });

    it('ignores one foreign key of a table, not the others', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('games', 'away_id'));
        Game::create(['home_id' => $other->id, 'away_id' => $other->id, 'played_on' => '2026-01-01']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link games(home_id) 1']);
    });

    it('is not covered by a relation that reads the column as the primary key', function () {
        Member::resolveRelationUsing('sponsoredById', fn (Member $member) => $member->hasMany(Member::class, 'sponsor_code'));
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('sponsoredById'), other: ['code' => 'O']);
        Member::create(['name' => 'c', 'sponsor_code' => 'O']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('code', Choice::Keep)->preview()))->toBe(['unknown_link members(sponsor_code) 1']);
    });

    it('leaves the mark column of earlier merges alone', function () {
        [$keep, $other] = twoMembers();
        Member::create(['name' => 'c', 'merged_into_id' => $other->id]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe([])->and(notesIn($preview))->not->toContain('members.merged_into_id');
    });

    it('counts a column of another table that is named like the mark column', function () {
        Schema::create('member_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merged_into_id')->constrained('members');
        });
        [$keep, $other] = twoMembers();
        DB::table('member_moves')->insert(['merged_into_id' => $other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link member_moves(merged_into_id) 1']);
    });

    it('does not count the other record itself', function () {
        [$keep, $other] = twoMembers();
        $other->update(['referrer_id' => $other->id]);
        $preview = Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep)->preview();
        expect(conflictsIn($preview))->toBe([])->and(notesIn($preview))->toContain('members.referrer_id');
    });

    it('counts the kept record until a pick gives it another value', function () {
        [$keep, $other] = twoMembers();
        $keep->update(['referrer_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['unknown_link members(referrer_id) 1'])
            ->and(conflictsIn($merge->pick('referrer_id', Choice::Take)->preview()))->toBe([]);
    });
});

describe('links from a table that Laravel cannot name', function () {
    it('stops on rows in a table without the prefix of the connection, also when it has a namesake with it', function () {
        [$keep, $other] = prefixedVendors(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('files'));
        DB::connection('prefixed')->insert('insert into vendor_files (vendor_id) values (?), (?)', [$other->id, $keep->id]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unknown_link "vendor_files"(vendor_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain("ignoreLink('\"vendor_files\"', 'vendor_id')");
    });

    it('checks what a delete does to those rows once the link is ignored by the name it was shown with', function () {
        [$keep, $other] = prefixedVendors(fn (Reconciliation $r) => $r->retire(Retire::Delete)->ignoreLink('"vendor_files"', 'vendor_id'));
        $other->files()->create();
        DB::connection('prefixed')->insert('insert into vendor_files (vendor_id) values (?)', [$other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([
            'unknown_link vendor_files(vendor_id) 1',
            'delete_cascades "vendor_files"(vendor_id) 1',
        ]);
    });

    it('does not ignore it by the name of its namesake with the prefix', function () {
        [$keep, $other] = prefixedVendors(fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id')->ignoreLink('vendor_files', 'vendor_id'));
        $other->files()->create();
        expect(notesIn(Reconcile::merge($keep, $other)->preview()))->toContain('"vendor_files".vendor_id')->not->toContain('vendor_files.vendor_id');
        DB::connection('prefixed')->insert('insert into vendor_files (vendor_id) values (?)', [$other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link "vendor_files"(vendor_id) 1']);
    });

    it('stops on rows in a table with a dot in its name, until it is ignored by that name', function (array $ignored, array $conflicts) {
        DB::statement('create table "old.files" (id integer primary key, customer_id integer references customers (id))');
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $ignored === [] ? $r : $r->ignoreLink(...$ignored));
        DB::insert('insert into "old.files" (customer_id) values (?)', [$other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe($conflicts);
    })->with([
        'not ignored' => [[], ['unknown_link "old.files"(customer_id) 1']],
        'ignored' => [['"old.files"', 'customer_id'], []],
        'a table of that name in another schema ignored' => [['old.files', 'customer_id'], ['unknown_link "old.files"(customer_id) 1']],
    ]);

    it('looks for the link and its rows where they were written', function () {
        DB::statement('create table "old.files" (id integer primary key, customer_id integer references customers (id))');
        [$keep, $other] = customerPair();
        DB::insert('insert into "old.files" (customer_id) values (?)', [$other->id]);
        DB::connection()->setReadPdo(new PDO('sqlite::memory:'));

        try {
            $preview = Reconcile::merge($keep, $other)->preview();
        } finally {
            DB::connection()->setReadPdo(null);
        }

        expect(conflictsIn($preview))->toBe(['unknown_link "old.files"(customer_id) 1']);
    });
});

describe('what a delete would do', function () {
    it('checks what a delete would do to rows still pointing at the record', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete)->ignoreLink('vendor_contacts', 'vendor_id')
            ->ignoreLink('vendor_notes', 'vendor_id')->ignoreLink('vendor_files', 'vendor_id');
        [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
        $other->contacts()->create(['name' => 'c']);
        $other->notes()->create();
        $other->files()->create();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([
            'delete_cascades vendor_contacts(vendor_id) 1',
            'delete_blocked vendor_files(vendor_id) 1',
            'delete_nullifies vendor_notes(vendor_id) 1',
        ]);
    });

    it('sees the rows behind a foreign key that spells the primary key in another case', function (Closure $configure, array $conflicts) {
        DB::statement('create table vendor_logs (id integer primary key, vendor_id integer references vendors (ID) on delete cascade)');
        Vendor::$configure = fn (Reconciliation $r) => $configure($r->retire(Retire::Delete));
        [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
        DB::table('vendor_logs')->insert(['vendor_id' => $other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe($conflicts);
    })->with([
        'not named' => [fn (Reconciliation $r) => $r, ['unknown_link vendor_logs(vendor_id) 1']],
        'ignored' => [fn (Reconciliation $r) => $r->ignoreLink('vendor_logs', 'vendor_id'), ['delete_cascades vendor_logs(vendor_id) 1']],
    ]);

    it('is fine with rows that move, and stops on rows left behind by a pick', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('contacts')->relation('files');
        [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
        $other->files()->create();
        [$first] = $other->contacts()->createMany([['name' => 'c'], ['name' => 'd']])->all();
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($merge->pick("contacts[{$first->id}]", Choice::Leave)->preview()))->toBe(['delete_cascades vendor_contacts(vendor_id) 1']);
    });

    it('stops on a paired row that stays, not on one that is deleted', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('contacts', pairOn: ['name']);
        [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
        $keep->contacts()->create(['name' => 'c']);
        $other->contacts()->create(['name' => 'c']);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades vendor_contacts(vendor_id) 1'])
            ->and(conflictsIn($merge->pick('contacts[c]', Choice::Delete)->preview()))->toBe([]);
    });

    it('counts a row once when two relations leave it', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('tags')->relation('castTags');
        [$keep, $other, $tag] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b']), Tag::create(['name' => 'x'])];
        $keep->tags()->attach($tag);
        $other->tags()->attach($tag);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_blocked customer_tag(customer_id) 1']);
    });

    it('gives an unknown link one conflict, not two', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete);
        [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
        $other->contacts()->create(['name' => 'c']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link vendor_contacts(vendor_id) 1']);
    });

    it('lets rows stay on a record that is kept as retired', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->ignoreLink('invoices', 'customer_id'));
        $order = $other->orders()->create(['status' => 'open']);
        $other->invoices()->create();
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick("orders[{$order->id}]", Choice::Leave)->preview()))->toBe([]);
    });

    it('stops on records merged into the other one earlier, whose mark still points at it', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete, 'merged_into_id'));
        Member::create(['name' => 'c', 'merged_into_id' => $other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['delete_blocked members(merged_into_id) 1']);
    });

    it('does not count the other record itself', function (Closure $configure) {
        [$keep, $other] = twoMembers($configure);
        $other->update(['referrer_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep);
        $merge = isset($merge->picks()["referrals[{$other->id}]"]) ? $merge->pick("referrals[{$other->id}]", Choice::Leave) : $merge;
        expect(conflictsIn($merge->preview()))->toBe([]);
    })->with([
        'behind an ignored link' => [fn (Reconciliation $r) => $r->retire(Retire::Delete)->ignoreLink('members', 'referrer_id')],
        'picked to stay' => [fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referrals')],
    ]);

    it('has a way out when the kept record points at the other one', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referrals'));
        $keep->update(['referrer_id' => $other->id]);
        $left = Reconcile::merge($keep, $other)->pick("referrals[{$keep->id}]", Choice::Leave);
        expect(conflictsIn($left->preview()))->toBe(['delete_blocked members(referrer_id) 1'])
            ->and(conflictsIn($left->pick('referrer_id', Choice::Take)->preview()))->toBe([]);
    });
});

describe('links to itself', function () {
    it('stops when a picked field would point at the kept or the retired record', function (string $target) {
        [$keep, $other] = twoMembers();
        $other->update(['referrer_id' => ['keep' => $keep->id, 'other' => $other->id][$target]]);
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(['self_link members(referrer_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain('referrer_id', Member::class." {$keep->id}")
            ->and(conflictsIn($merge->pick('referrer_id', Choice::Keep)->preview()))->toBe([]);
    })->with(['keep', 'other']);

    it('follows a foreign key to another column than the primary key', function () {
        [$keep, $other] = twoMembers(keep: ['code' => 'K'], other: ['sponsor_code' => null]);
        $other->update(['sponsor_code' => 'K']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['self_link members(sponsor_code) 1'])->and($preview->conflicts[0]->detail)->toContain('sponsor_code');
    });

    it('reads an empty foreign key as pointing at nothing', function () {
        Member::create(['name' => 'c', 'code' => 'C']);
        [$keep, $other] = twoMembers(keep: ['sponsor_code' => 'C']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('sponsor_code', Choice::Take)->preview()))->toBe([]);
    });

    it('is not misled by a column of another table with the name of a picked field', function () {
        Schema::create('member_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('members');
        });
        [$keep, $other] = twoMembers();
        $other->update(['referrer_id' => $keep->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['self_link members(referrer_id) 1']);
    });

    it('goes by all columns of a foreign key as they are after the picks', function () {
        Schema::drop('vendors');
        DB::statement('create table vendors (id integer primary key, name varchar, slug varchar, email varchar, region varchar, parent_id integer, unique (region, id), foreign key (region, parent_id) references vendors (region, id))');
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete)->ignoreLink('vendors', 'parent_id');
        $parent = Vendor::create(vendorRow(region: 'north'));
        [$keep, $other] = [Vendor::create([...vendorRow(region: 'north'), 'parent_id' => $parent->id]), Vendor::create(vendorRow(region: 'south'))];
        $other->update(['parent_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other)->pick('region', Choice::Take);
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($merge->pick('parent_id', Choice::Take)->preview()))->toBe(['self_link vendors(region,parent_id) 1']);
    });

    it('lets a picked field point at any other record', function () {
        [$keep, $other] = twoMembers(other: ['referrer_id' => Member::create(['name' => 'c'])->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('stops when the kept record is among the rows that move', function (string $relation, string $path, Choice $stay) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation($relation));
        $keep->update(['referrer_id' => $other->id]);
        $path = str_replace('{keep}', (string) $keep->id, $path);
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(['self_link members(referrer_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain($path)
            ->and(conflictsIn($merge->pick($path, $stay)->preview()))->toBe([]);
    })->with([
        'has-many' => ['referrals', 'referrals[{keep}]', Choice::Leave],
        'has-one' => ['referral', 'referral', Choice::Keep],
    ]);

    it('moves the other rows of such a relation, the other record itself included', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals'));
        Member::create(['name' => 'c', 'referrer_id' => $other->id]);
        $other->update(['referrer_id' => $other->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep)->preview()))->toBe([]);
    });

    it('stops when a pivot row would link the kept record to itself or to the retired one', function (string $target) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('friends')->ignoreLink('member_links', 'friend_id'));
        $friend = ['keep' => $keep->id, 'other' => $other->id][$target];
        $other->friends()->attach([$friend, Member::create(['name' => 'c'])->id]);
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(['self_link member_links(member_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain("friends[{$friend}]")
            ->and(conflictsIn($merge->pick("friends[{$friend}]", Choice::Leave)->preview()))->toBe([]);
    })->with(['keep', 'other']);

    it('recognises itself in a pivot that goes by another column than the primary key', function (string $code, array $conflicts) {
        Schema::create('member_ties', function (Blueprint $table) {
            $table->foreignId('member_id')->constrained();
            $table->string('friend_code');
        });
        Member::resolveRelationUsing('ties', fn (Member $member) => $member->belongsToMany(Member::class, 'member_ties', 'member_id', 'friend_code', 'id', 'code'));
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('ties'), ['code' => 'K'], ['code' => 'O']);
        DB::table('member_ties')->insert(['member_id' => $other->id, 'friend_code' => $code === 'the key of the kept record' ? (string) $keep->id : $code]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe($conflicts);
    })->with([
        ['K', ['self_link member_ties(member_id) 1']],
        ['O', ['self_link member_ties(member_id) 1']],
        ['the key of the kept record', []],
    ]);

    it('sees only the named side of a pivot between a model and itself', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('friends'));
        Member::create(['name' => 'c'])->friends()->attach($other);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unknown_link member_links(friend_id) 1']);
    });
});

describe('links to itself that have no foreign key', function () {
    it('stops when a picked field would point at the kept or the retired record', function (string $relation, string $target) {
        [$keep, $other] = vendorFamily(fn (Reconciliation $r) => $r->relation($relation));
        $other->update(['parent_id' => ['keep' => $keep->id, 'other' => $other->id][$target]]);
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        // Nothing was picked: filling a blank takes it.
        expect($preview->fieldChoices['parent_id'])->toBe('take')
            ->and(conflictsIn($preview))->toBe(['self_link vendors(parent_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain('parent_id', Vendor::class." {$keep->id}", ['keep' => 'itself', 'other' => 'retired'][$target])
            ->and(conflictsIn($merge->pick('parent_id', Choice::Keep)->preview()))->toBe([]);
    })->with(['has-many' => 'children', 'has-one' => 'child'])->with(['keep', 'other']);

    it('lets the field point at any other record, or at nothing', function () {
        [$keep, $other] = vendorFamily(fn (Reconciliation $r) => $r->relation('children'));
        $third = Vendor::create(vendorRow());
        $other->update(['parent_id' => $third->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
        $keep->update(['parent_id' => $third->id]);
        $other->update(['parent_id' => null]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('parent_id', Choice::Take)->preview()))->toBe([]);
    });

    it('reports one column once, whatever names it', function () {
        [$keep, $other] = vendorFamily(fn (Reconciliation $r) => $r->relation('children')->relation('child'));
        $other->update(['parent_id' => $keep->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['self_link vendors(parent_id) 1']);

        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals')->relation('referral'));
        $other->update(['referrer_id' => $keep->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['self_link members(referrer_id) 1']);
    });

    it('goes by the type a morph link ends up with', function (?string $keepType, string $otherType, Choice $type, array $conflicts) {
        [$keep, $other] = vendorFamily(fn (Reconciliation $r) => $r->relation('wards'));
        $keep->update(['parent_type' => $keepType]);
        $other->update(['parent_type' => $otherType, 'parent_id' => $keep->id]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('parent_type', $type)->preview()))->toBe($conflicts);
    })->with([
        'its own type, taken' => [null, Vendor::class, Choice::Take, ['self_link vendors(parent_id) 1']],
        'its own type, kept' => [Vendor::class, Customer::class, Choice::Keep, ['self_link vendors(parent_id) 1']],
        'another type, taken' => [Vendor::class, Customer::class, Choice::Take, []],
        'another type, kept' => [Customer::class, Vendor::class, Choice::Keep, []],
    ]);

    it('is not misled by a relation to another table that has a column of that name', function () {
        [$keep, $other] = vendorFamily(fn (Reconciliation $r) => $r->relation('elsewhere'));
        Schema::table('vendor_notes', fn (Blueprint $table) => $table->unsignedBigInteger('parent_id')->nullable());
        Vendor::resolveRelationUsing('elsewhere', fn (Vendor $vendor) => $vendor->hasMany(VendorNote::class, 'parent_id'));
        $other->update(['parent_id' => $keep->id]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices['parent_id'])->toBe('take')->and(conflictsIn($preview))->toBe([]);
    });

    it('does not take the column of a pivot for one of its own with the same name', function () {
        Schema::table('members', fn (Blueprint $table) => $table->unsignedBigInteger('member_id')->nullable());
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('friends'));
        $other->update(['member_id' => $keep->id]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices['member_id'])->toBe('take')->and(conflictsIn($preview))->toBe([]);
    });

    it('looks for it where it was written', function () {
        [$keep, $other] = vendorFamily(fn (Reconciliation $r) => $r->relation('children'));
        $other->update(['parent_id' => $keep->id]);
        DB::connection()->setReadPdo(new PDO('sqlite::memory:'));

        try {
            $preview = Reconcile::merge($keep, $other)->preview();
        } finally {
            DB::connection()->setReadPdo(null);
        }

        expect(conflictsIn($preview))->toBe(['self_link vendors(parent_id) 1']);
    });
});

describe('unique clashes on moving rows', function () {
    it('finds a unique clash on moving rows, and none when pairing on those columns', function (?array $pairOn, bool $blocked) {
        Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: $pairOn);
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'y']);
        expect(Reconcile::merge($keep, $other)->preview()->isBlocked())->toBe($blocked);
    })->with([[null, true], [['line_1'], false]]);

    it('counts the rows that clash, names them, and lets them be left behind', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('addresses'));
        $keep->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'x'], ['line_1' => 'Main 2', 'city' => 'x'], ['line_1' => 'Main 3', 'city' => 'x']]);
        [$one, $two] = $other->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'y'], ['line_1' => 'Main 2', 'city' => 'y'], ['line_1' => 'Main 4', 'city' => 'y']])->all();
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        $left = $merge->pick("addresses[{$one->id}]", Choice::Leave);
        expect(conflictsIn($preview))->toBe(['unique_clash addresses(customer_id,line_1) 2'])
            ->and($preview->conflicts[0]->detail)->toContain("addresses[{$one->id}]", "addresses[{$two->id}]", 'line_1')->not->toContain('Main')
            ->and(conflictsIn($left->preview()))->toBe(['unique_clash addresses(customer_id,line_1) 1'])
            ->and(conflictsIn($left->pick("addresses[{$two->id}]", Choice::Leave)->preview()))->toBe([]);
    });

    it('names a row by its primary key when the relation pairs on columns, because its path holds what is in them', function () {
        Schema::table('addresses', fn (Blueprint $table) => $table->unique(['customer_id', 'city']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1']));
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $row = $other->addresses()->create(['line_1' => 'Main 2', 'city' => 'x']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unique_clash addresses(customer_id,city) 1'])
            ->and($preview->conflicts[0]->detail)->toContain("row {$row->id} of addresses")->not->toContain('Main');
    });

    it('sees the rows of the kept record that a scope or a soft delete hides', function (array $hidden) {
        Schema::table('orders', fn (Blueprint $table) => $table->unique(['customer_id', 'status']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders'));
        Order::create(['customer_id' => $keep->id, 'status' => 'open', ...$hidden]);
        $other->orders()->create(['status' => 'open']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_clash orders(customer_id,status) 1']);
    })->with(['scope' => [['archived' => true]], 'soft delete' => [['deleted_at' => '2026-01-01 00:00:00']]]);

    it('clashes on any row of the kept record when the index has no other column', function () {
        Schema::table('invoices', fn (Blueprint $table) => $table->unique(['customer_id']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('invoices'));
        $other->invoices()->create();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
        $keep->invoices()->create();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_clash invoices(customer_id) 1']);
    });

    it('treats a primary key over several columns as a unique index', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('rankedTags'));
        [$first, $second, $third] = [Tag::create(['name' => 'x']), Tag::create(['name' => 'y']), Tag::create(['name' => 'z'])];
        $keep->rankedTags()->attach($first, ['position' => 1]);
        $other->rankedTags()->attach([$second->id => ['position' => 1], $third->id => ['position' => 2]]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unique_clash member_ranks(member_id,position) 1'])
            ->and($preview->conflicts[0]->detail)->toContain("rankedTags[{$second->id}]")->not->toContain("rankedTags[{$third->id}]")->not->toContain('pair the relation');
    });

    it('never clashes on a null', function (?string $role, array $conflicts) {
        Schema::table('customer_tag', fn (Blueprint $table) => $table->unique(['customer_id', 'role']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('tags'));
        $keep->tags()->attach(Tag::create(['name' => 'x']), ['role' => $role]);
        $other->tags()->attach(Tag::create(['name' => 'y']), ['role' => $role]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe($conflicts);
    })->with(['null' => [null, []], 'a value' => ['owner', ['unique_clash customer_tag(customer_id,role) 1']]]);

    it('lets the collation of the column decide what is the same', function () {
        Schema::drop('addresses');
        DB::statement('create table addresses (id integer primary key, customer_id integer not null references customers (id), line_1 varchar collate nocase not null, city varchar, unique (customer_id, line_1))');
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1']));
        $keep->addresses()->create(['line_1' => 'main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'MAIN 1', 'city' => 'x']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_clash addresses(customer_id,line_1) 1']);
    });

    it('compares a morph relation within its own type, unless the index leaves the type out', function (array $index, array $conflicts) {
        Schema::table('comments', fn (Blueprint $table) => $table->unique($index));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('comments'));
        DB::table('comments')->insert(['commentable_type' => Vendor::class, 'commentable_id' => $keep->id, 'body' => 'hi']);
        $other->comments()->create(['body' => 'hi']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe($conflicts);
    })->with([
        'type in the index' => [['commentable_type', 'commentable_id', 'body'], []],
        'type left out' => [['commentable_id', 'body'], ['unique_clash comments(commentable_id,body) 1']],
    ]);

    it('finds a clash within one morph type', function () {
        Schema::table('comments', fn (Blueprint $table) => $table->unique(['commentable_type', 'commentable_id', 'body']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('comments'));
        $keep->comments()->create(['body' => 'hi']);
        $other->comments()->create(['body' => 'hi']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_clash comments(commentable_type,commentable_id,body) 1']);
    });

    it('never clashes on a pivot row both records have', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('labels')->relation('tags'));
        [$label, $tag] = [Label::create(['name' => 'x']), Tag::create(['name' => 'x'])];
        foreach ([$keep, $other] as $customer) {
            $customer->labels()->attach($label);
            $customer->tags()->attach($tag);
        }
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('looks only at the pivot rows of its own morph type', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('labels'));
        $other->labels()->attach($label = Label::create(['name' => 'x']));
        DB::table('labelables')->insert(array_map(fn (Customer $customer): array => [
            'label_id' => $label->id, 'labelable_type' => Vendor::class, 'labelable_id' => $customer->id,
        ], [$keep, $other]));
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('finds a pivot row whose key is cast to an enum', function () {
        Schema::table('customer_tag', fn (Blueprint $table) => $table->unique(['customer_id', 'role']));
        $pivot = new class extends Pivot
        {
            protected $table = 'customer_tag';

            protected $casts = ['tag_id' => Priority::class];
        };
        Customer::resolveRelationUsing('priorityTags', fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'customer_tag')->using($pivot::class)->withPivot('role'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('priorityTags'));
        $tags = array_map(fn (Priority $priority): Tag => Tag::create(['id' => $priority->value, 'name' => 'x']), array_slice(Priority::cases(), 0, 2));
        $keep->tags()->attach($tags[0], ['role' => 'owner']);
        $other->tags()->attach($tags[1], ['role' => 'owner']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_clash customer_tag(customer_id,role) 1']);
    });

    it('lets a relation on the same connection under another name move along', function () {
        $file = tempnam(sys_get_temp_dir(), 'reconcile');
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => true]);
        $migration = dirname(__DIR__, 2).'/database/migrations/2026_12_14_000000_create_fixture_tables.php';
        DB::usingConnection('second', fn () => (require $migration)->up());
        Member::resolveRelationUsing('fixedAwayGames', fn (Member $member) => new HasMany((new Game)->setConnection('second')->newQuery(), $member, 'games.away_id', 'id'));
        twoMembers(fn (Reconciliation $r) => $r->relation('homeGames')->relation('fixedAwayGames'));
        $name = method_exists(Connection::class, 'getDirectPdo') ? 'second::direct' : 'second::write';
        $member = fn (): Member => tap((new Member)->setConnection($name)->fill(['name' => 'x']))->save();
        [$keep, $other] = [$member(), $member()];
        foreach ([$keep, $other] as $both) {
            DB::connection('second')->table('games')->insert(['home_id' => $both->id, 'away_id' => $both->id, 'played_on' => '2026-01-01']);
        }

        try {
            $preview = Reconcile::merge($keep, $other)->preview();
        } finally {
            unlink($file);
        }

        expect(conflictsIn($preview))->toBe(array_fill(0, 2, 'unique_clash games(home_id,away_id,played_on) 1'));
    });

    it('is not misled by a relation to another table whose column has the same name', function () {
        Schema::create('replays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('away_id')->constrained('members');
        });
        $replay = (new Game)->setTable('replays');
        Member::resolveRelationUsing('elsewhere', fn (Member $member) => new HasMany($replay->newQuery(), $member, 'replays.away_id', 'id'));
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('homeGames')->relation('elsewhere')->ignoreLink('games', 'away_id'));
        $replay->newQuery()->insert(['away_id' => $other->id]);
        // Only home_id moves, so these end up as kept against other and kept against kept.
        Game::create(['home_id' => $keep->id, 'away_id' => $other->id, 'played_on' => '2026-01-01']);
        Game::create(['home_id' => $other->id, 'away_id' => $keep->id, 'played_on' => '2026-01-01']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->moving['elsewhere'])->toHaveCount(1)->and(conflictsIn($preview))->toBe([]);
    });

    it('lets a morph link move along only for rows of its own type', function (string $type, array $conflicts) {
        Schema::table('comments', function (Blueprint $table) {
            $table->unsignedBigInteger('author_id')->nullable();
            $table->unique(['author_id', 'commentable_type', 'commentable_id']);
        });
        Customer::resolveRelationUsing('written', fn (Customer $customer) => $customer->hasMany(Comment::class, 'author_id'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('written')->relation('comments'));
        $other->comments()->create(['body' => 'by nobody']);
        foreach ([$keep, $other] as $customer) {
            DB::table('comments')->insert(['author_id' => $customer->id, 'commentable_type' => $type, 'commentable_id' => $customer->id, 'body' => 'x']);
        }
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe($conflicts);
    })->with([
        'another type' => [Vendor::class, []],
        'its own type' => [Customer::class, array_fill(0, 2, 'unique_clash comments(author_id,commentable_type,commentable_id) 1')],
    ]);

    it('compares rows as they are after both of their links moved', function (Closure $games, int $clashes) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('homeGames')->relation('awayGames'));
        foreach ($games($keep->id, $other->id) as [$home, $away]) {
            Game::create(['home_id' => $home, 'away_id' => $away, 'played_on' => '2026-01-01']);
        }
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(count($preview->conflicts))->toBe($clashes);
    })->with([
        'a row on the other record twice, and one on the kept record twice' => [fn ($keep, $other) => [[$other, $other], [$keep, $keep]], 2],
        'two rows that become the same' => [fn ($keep, $other) => [[$keep, $other], [$other, $keep]], 2],
        'a single row' => [fn ($keep, $other) => [[$other, $other]], 0],
    ]);

    it('needs no list of keys for thousands of rows', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('addresses'));
        foreach ([$keep, $other] as $customer) {
            foreach (array_chunk(range(1, 3000), 500) as $numbers) {
                DB::table('addresses')->insert(array_map(fn (int $number): array => ['customer_id' => $customer->id, 'line_1' => "Main {$number}", 'city' => 'x'], $numbers));
            }
        }
        $merge = Reconcile::merge($keep, $other);
        DB::enableQueryLog();
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(['unique_clash addresses(customer_id,line_1) 3000'])
            ->and(strlen($preview->conflicts[0]->detail))->toBeLessThan(600)
            ->and(max(array_map(fn (array $query): int => count($query['bindings']), DB::getQueryLog())))->toBeLessThan(10);
    });
});

describe('unique values of picked fields', function () {
    it('moves a unique value, and stops when it cannot', function () {
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'email' => 'a@x.nl'])];
        expect(Reconcile::merge($keep, $other)->preview()->uniqueMoves)->toBe(['email' => 'a@x.nl']);

        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$v1, $v2] = [Vendor::create(vendorRow(slug: '', email: null, region: 'north')), Vendor::create(vendorRow(slug: 'acme', email: 'a@x.nl', region: 'south'))];
        Vendor::create(vendorRow(slug: 'third', email: 'a@x.nl', region: 'north'));
        $kinds = collect(Reconcile::merge($v1, $v2)->pick('slug', Choice::Take)->preview()->conflicts)->pluck('kind');
        expect($kinds)->toContain(ConflictKind::UniqueValueCannotClear, ConflictKind::UniqueValueHeldElsewhere);
    });

    it('moves the value as it is stored, and only while it is picked', function () {
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'email' => ' a@x.nl'])];
        $merge = Reconcile::merge($keep, $other);
        expect($merge->preview()->uniqueMoves)->toBe(['email' => ' a@x.nl'])
            ->and($merge->pick('email', Choice::Keep)->preview()->uniqueMoves)->toBe([]);
    });

    it('clears only the columns that can be empty', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other] = [Vendor::create(vendorRow(region: 'north')), Vendor::create(vendorRow(email: 'a@x.nl', region: 'south'))];
        $preview = Reconcile::merge($keep, $other)->pick('region', Choice::Take)->preview();
        expect($preview->uniqueMoves)->toBe(['email' => 'a@x.nl'])->and(conflictsIn($preview))->toBe([]);
    });

    it('moves nothing when nobody holds the values the kept record ends up with', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other] = [Vendor::create(vendorRow(region: 'north')), Vendor::create(vendorRow(email: 'a@x.nl', region: 'south'))];
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices['email'])->toBe('take')->and($preview->uniqueMoves)->toBe([])->and(conflictsIn($preview))->toBe([]);
    });

    it('reads a column of the index that is not compared from the kept record', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id')->ignore('region');
        [$keep, $other] = [Vendor::create(vendorRow(region: 'north')), Vendor::create(vendorRow(email: 'a@x.nl', region: 'south'))];
        $third = Vendor::create(vendorRow(email: 'a@x.nl', region: 'north'));
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unique_value_held_elsewhere vendors(email,region) 1'])
            ->and($preview->conflicts[0]->detail)->toContain(Vendor::class." {$third->id}", 'email')->not->toContain('a@x.nl')->not->toContain('north')
            ->and($preview->uniqueMoves)->toBe([]);
    });

    it('never clashes on a null', function () {
        Schema::table('customers', fn (Blueprint $table) => $table->unique(['phone', 'nickname']));
        $customer = fn (?string $phone) => DB::table('customers')->insertGetId(['name' => 'x', 'phone' => $phone]);
        [$keep, $other] = [Customer::query()->findOrFail($customer(null)), Customer::query()->findOrFail($customer('06'))];
        $customer('06');
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices['phone'])->toBe('take')->and($preview->uniqueMoves)->toBe([])->and(conflictsIn($preview))->toBe([]);
    });

    it('sees a third record that a soft delete hides', function () {
        // The other record can only hold the same value as a third one when the index has another column too.
        Schema::table('customers', fn (Blueprint $table) => $table->unique(['phone', 'vip']));
        [$keep, $other] = [Customer::create(['name' => 'a', 'vip' => false]), Customer::create(['name' => 'b', 'phone' => '06', 'vip' => true])];
        Customer::create(['name' => 'c', 'phone' => '06', 'vip' => false])->delete();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_value_held_elsewhere customers(phone,vip) 1']);
    });

    it('lets the collation of the column decide what is the same', function () {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('alias')->nullable()->collation('nocase');
            $table->unique(['alias', 'region']);
        });
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other] = [Vendor::create(vendorRow(region: 'north')), Vendor::create([...vendorRow(region: 'south'), 'alias' => 'acme'])];
        Vendor::create([...vendorRow(region: 'north'), 'alias' => 'ACME']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_value_held_elsewhere vendors(alias,region) 1']);
    });

    it('does not find the kept record itself', function () {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('alias')->nullable()->collation('nocase');
            $table->unique(['alias', 'region']);
        });
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other] = [Vendor::create([...vendorRow(region: 'north'), 'alias' => 'ACME']), Vendor::create([...vendorRow(region: 'south'), 'alias' => 'acme'])];
        $preview = Reconcile::merge($keep, $other)->pick('alias', Choice::Take)->preview();
        expect(conflictsIn($preview))->toBe([])->and($preview->uniqueMoves)->toBe([]);
    });

    it('looks at unique indexes only', function () {
        Schema::table('customers', fn (Blueprint $table) => $table->index(['phone']));
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'phone' => '06'])];
        Customer::create(['name' => 'c', 'phone' => '06']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe([])->and($preview->uniqueMoves)->toBe([]);
    });

    it('says which column cannot be empty', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other] = [Vendor::create(vendorRow(slug: 'kept')), Vendor::create(vendorRow(slug: 'acme'))];
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->pick('slug', Choice::Take)->preview();
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($preview))->toBe(['unique_value_cannot_clear vendors(slug) 1'])
            ->and($preview->conflicts[0]->detail)->toContain('slug', Vendor::class." {$other->id}")->not->toContain('acme')
            ->and($preview->uniqueMoves)->toBe([]);
    });
});

describe('unique values that other rows point at', function () {
    it('stops when clearing one would empty or break those links, whatever the foreign key does', function (string $onUpdate) {
        Schema::drop('member_badges');
        DB::statement("create table member_badges (id integer primary key, member_code varchar references members (code) on update {$onUpdate})");
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), other: ['code' => 'NL-7']);
        Member::create(['name' => 'c', 'code' => 'NL-8']);
        Badge::query()->insert([['member_code' => 'NL-7'], ['member_code' => 'NL-7'], ['member_code' => 'NL-8']]);
        $merge = Reconcile::merge($keep, $other);
        $preview = $merge->preview();
        expect($preview->uniqueMoves)->toBe(['code' => 'NL-7'])
            ->and(conflictsIn($preview))->toBe(['unique_value_referenced member_badges(member_code) 2'])
            ->and($preview->conflicts[0]->detail)->toContain('code', 'member_badges', 'member_code', '2', 'Pick keep')->not->toContain('NL-7')
            ->and(conflictsIn($merge->pick('code', Choice::Keep)->preview()))->toBe([]);
    })->with(['cascade', 'set null', 'no action']);

    it('stops next to the conflict for a link that is not ignored', function () {
        [$keep, $other] = twoMembers(other: ['code' => 'NL-7']);
        Badge::create(['member_code' => 'NL-7']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([
            'unknown_link member_badges(member_code) 1',
            'unique_value_referenced member_badges(member_code) 1',
        ]);
    });

    it('counts the columns of the two records themselves, whatever is picked for them', function (string $holder, Choice $choice) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('members', 'sponsor_code'), other: ['code' => 'NL-7']);
        Member::create(['name' => 'c', 'code' => 'NL-8']);
        ['keep' => $keep, 'other' => $other][$holder]->update(['sponsor_code' => 'NL-7']);
        ['keep' => $other, 'other' => $keep][$holder]->update(['sponsor_code' => 'NL-8']);
        $merge = Reconcile::merge($keep, $other)->pick('sponsor_code', $choice);
        expect(conflictsIn($merge->preview()))->toContain('unique_value_referenced members(sponsor_code) 1')
            ->and(conflictsIn($merge->pick('code', Choice::Keep)->preview()))->not->toContain('unique_value_referenced members(sponsor_code) 1');
    })->with(['keep', 'other'])->with(['kept' => Choice::Keep, 'taken' => Choice::Take]);

    it('goes by all columns of a foreign key, and names the field that would be cleared', function () {
        Schema::table('members', fn (Blueprint $table) => $table->unique(['code', 'name']));
        DB::statement('create table member_passes (id integer primary key, holder varchar, code varchar, foreign key (holder, code) references members (name, code))');
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_passes', 'holder'), other: ['code' => 'NL-7']);
        // With a null in it the key points at nothing.
        DB::table('member_passes')->insert([['holder' => 'b', 'code' => 'NL-7'], ['holder' => null, 'code' => 'NL-7']]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unique_value_referenced member_passes(holder,code) 1'])
            ->and($preview->conflicts[0]->detail)->toStartWith('Taking code needs it cleared');
    });

    it('stops when taking one would empty or break the links to the kept record, unless those rows follow it', function (string $onUpdate, array $conflicts) {
        Schema::drop('member_badges');
        DB::statement("create table member_badges (id integer primary key, member_code varchar references members (code) on update {$onUpdate})");
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), ['code' => 'NL-1'], ['code' => 'NL-7']);
        Badge::query()->insert([['member_code' => 'NL-1'], ['member_code' => 'NL-1']]);
        $taken = Reconcile::merge($keep, $other)->pick('code', Choice::Take);
        $preview = $taken->preview();
        expect(conflictsIn($preview))->toBe($conflicts)
            ->and(conflictsIn($taken->pick('code', Choice::Keep)->preview()))->toBe([]);
        foreach ($preview->conflicts as $conflict) {
            expect($conflict->detail)->toStartWith('Taking code replaces it on '.Member::class." {$keep->id}")
                ->toContain('member_badges', 'member_code: 2', 'Pick keep for code')->not->toContain('NL-');
        }
    })->with([
        ['set null', ['unique_value_referenced member_badges(member_code) 2']],
        ['restrict', ['unique_value_referenced member_badges(member_code) 2']],
        ['no action', ['unique_value_referenced member_badges(member_code) 2']],
        ['cascade', []],
    ]);

    it('sees the rows behind a foreign key that spells the column in another case', function () {
        DB::statement('create table member_cards (id integer primary key, member_code varchar references members (CODE) on update set null)');
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_cards', 'member_code'), ['code' => 'NL-1'], ['code' => 'NL-7']);
        DB::table('member_cards')->insert([['member_code' => 'NL-1'], ['member_code' => 'NL-7'], ['member_code' => 'NL-7']]);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('code', Choice::Take)->preview()))->toBe([
            'unique_value_referenced member_cards(member_code) 2',
            'unique_value_referenced member_cards(member_code) 1',
        ]);
    });

    it('stops when rows that follow the kept record would follow it to an empty value', function () {
        Schema::drop('member_badges');
        DB::statement('create table member_badges (id integer primary key, member_code varchar references members (code) on update cascade)');
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), keep: ['code' => 'NL-1']);
        Badge::create(['member_code' => 'NL-1']);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($merge->pick('code', Choice::Take)->preview()))->toBe(['unique_value_referenced member_badges(member_code) 1']);
    });

    it('lets rows follow a key over several columns, whatever the other record has in the ones that stay', function () {
        Schema::table('members', fn (Blueprint $table) => $table->unique(['name', 'code']));
        DB::statement('create table member_passes (id integer primary key, holder varchar, code varchar, foreign key (holder, code) references members (name, code) on update cascade)');
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_passes', 'holder'), keep: ['code' => 'NL-1']);
        DB::table('member_passes')->insert(['holder' => 'a', 'code' => 'NL-1']);
        $merge = Reconcile::merge($keep, $other)->pick('name', Choice::Take);
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($merge->pick('code', Choice::Take)->preview()))->toBe(['unique_value_referenced member_passes(holder,code) 1']);
    });

    it('finds no links to a kept record that has the field empty', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), other: ['code' => 'NL-7']);
        Badge::create(['member_code' => null]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices['code'])->toBe('take')->and(conflictsIn($preview))->toBe([]);
    });

    it('tells the rows of the two records apart', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), ['code' => 'NL-1'], ['code' => 'NL-7']);
        Badge::query()->insert([['member_code' => 'NL-1'], ['member_code' => 'NL-7'], ['member_code' => 'NL-7']]);
        $preview = Reconcile::merge($keep, $other)->pick('code', Choice::Take)->preview();
        expect(conflictsIn($preview))->toBe(['unique_value_referenced member_badges(member_code) 2', 'unique_value_referenced member_badges(member_code) 1'])
            ->and($preview->conflicts[0]->detail)->toStartWith('Taking code needs it cleared on '.Member::class." {$other->id}")
            ->and($preview->conflicts[1]->detail)->toStartWith('Taking code replaces it on '.Member::class." {$keep->id}");
    });

    it('stops on a link to the kept record that is only noted, because the other one has no rows there', function () {
        [$keep, $other] = twoMembers(keep: ['code' => 'NL-1'], other: ['code' => 'NL-7']);
        Badge::create(['member_code' => 'NL-1']);
        $preview = Reconcile::merge($keep, $other)->pick('code', Choice::Take)->preview();
        expect(conflictsIn($preview))->toBe(['unique_value_referenced member_badges(member_code) 1'])
            ->and(notesIn($preview))->toContain('member_badges.member_code');
    });

    it('stops when one column of a key over several would change under the rows of the kept record', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('seats'), ['region' => 'south'], ['region' => 'north']);
        Seat::create(['member_id' => $keep->id, 'region' => null]);
        $merge = Reconcile::merge($keep, $other)->pick('region', Choice::Take);
        expect(conflictsIn($merge->preview()))->toBe([]);
        Seat::create(['member_id' => $keep->id, 'region' => 'south']);
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(['unique_value_referenced member_seats(region,member_id) 1'])
            ->and($preview->conflicts[0]->detail)->toStartWith('Taking region replaces it on')->toEndWith('Pick keep for region.')
            ->and($preview->uniqueMoves)->toBe([]);
    });

    it('leaves a picked field alone that nothing has to clear', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_seats', 'member_id'), other: ['region' => 'north', 'code' => 'NL-7']);
        Seat::create(['member_id' => $other->id, 'region' => 'north']);
        $preview = Reconcile::merge($keep, $other)->preview();
        // Its unique index has the primary key in it, so the kept record can't hold the same values.
        expect($preview->fieldChoices['region'])->toBe('take')->and($preview->uniqueMoves)->toBe(['code' => 'NL-7'])->and(conflictsIn($preview))->toBe([]);
    });
});

describe('ignored unique indexes', function () {
    it('names the index that a moving row would break, and passes over it once it is ignored', function (array $ignored, array $conflicts) {
        // Nobody has an open order, so this index wouldn't break. Its condition can't be seen from here.
        DB::statement("create unique index Orders_One_Open on orders (customer_id) where status = 'open'");
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->ignoreUnique(...$ignored));
        $keep->orders()->create(['status' => 'paid']);
        $other->orders()->create(['status' => 'paid']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe($conflicts);
        foreach ($preview->conflicts as $conflict) {
            expect($conflict->detail)->toContain('orders_one_open');
        }
    })->with([
        'not ignored' => [[], ['unique_clash orders(customer_id) 1']],
        'ignored as Laravel gives the name' => [['orders_one_open'], []],
        'ignored as the index was created' => [['Orders_One_Open'], []],
    ]);

    it('still checks the other indexes of a moved table', function () {
        DB::statement("create unique index orders_one_open on orders (customer_id) where status = 'open'");
        Schema::table('orders', fn (Blueprint $table) => $table->unique(['customer_id', 'status']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->ignoreUnique('orders_one_open'));
        $keep->orders()->create(['status' => 'paid']);
        $other->orders()->create(['status' => 'paid']);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unique_clash orders(customer_id,status) 1'])
            ->and($preview->conflicts[0]->detail)->toContain('orders_customer_id_status_unique');
    });

    it('passes over an index of a pivot table', function () {
        Schema::table('customer_tag', fn (Blueprint $table) => $table->unique(['customer_id', 'role']));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('tags')->ignoreUnique('customer_tag_customer_id_role_unique'));
        $keep->tags()->attach(Tag::create(['name' => 'x']), ['role' => 'owner']);
        $other->tags()->attach(Tag::create(['name' => 'y']), ['role' => 'owner']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('moves no value for a picked field under an ignored index', function () {
        Customer::$configure = fn (Reconciliation $r) => $r->ignoreUnique('customers_email_unique');
        [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'email' => 'a@x.nl'])];
        $preview = Reconcile::merge($keep, $other)->preview();
        expect($preview->fieldChoices['email'])->toBe('take')->and(conflictsIn($preview))->toBe([])->and($preview->uniqueMoves)->toBe([]);
    });

    it('gives no conflict for a picked field under an ignored index, and still checks the others', function (array $ignored, array $conflicts) {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id')->ignoreUnique(...$ignored);
        [$keep, $other] = [Vendor::create(vendorRow(region: 'north')), Vendor::create(vendorRow(email: 'a@x.nl', region: 'south'))];
        Vendor::create(vendorRow(email: 'a@x.nl', region: 'north'));
        $preview = Reconcile::merge($keep, $other)->pick('slug', Choice::Take)->preview();
        expect(conflictsIn($preview))->toBe(array_values($conflicts))->and($preview->uniqueMoves)->toBe([]);
        foreach (array_keys($conflicts) as $position => $index) {
            expect($preview->conflicts[$position]->detail)->toContain($index);
        }
    })->with([
        'none' => [[], [
            'vendors_email_region_unique' => 'unique_value_held_elsewhere vendors(email,region) 1',
            'vendors_slug_unique' => 'unique_value_cannot_clear vendors(slug) 1',
        ]],
        'one' => [['vendors_slug_unique'], ['vendors_email_region_unique' => 'unique_value_held_elsewhere vendors(email,region) 1']],
        'the other' => [['vendors_email_region_unique'], ['vendors_slug_unique' => 'unique_value_cannot_clear vendors(slug) 1']],
        'both' => [['vendors_email_region_unique', 'vendors_slug_unique'], []],
    ]);

    it('adds up the indexes of several calls', function () {
        $reconciliation = (new Reconciliation(Customer::class))->ignoreUnique('a', 'b')->ignoreUnique('c');
        expect($reconciliation->ignoredUniques())->toBe(['a', 'b', 'c']);
    });
});

describe('deleting one of the two records as a related row', function () {
    it('stops when the kept record is the paired row to delete', function (Closure $relate, string $path, bool $pick) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $relate($r, $pick ? Shared::Leave : Shared::Delete));
        $keep->update(['referrer_id' => $other->id]);
        // Pairs with the kept record by name, as a row of the other one.
        Member::create(['name' => 'a', 'referrer_id' => $keep->id]);
        $row = $path === 'referral' ? $path : "row {$keep->id} of referrals";
        $merge = Reconcile::merge($keep, $other);
        $merge = $pick ? $merge->pick($path, Choice::Delete) : $merge;
        $preview = $merge->preview();
        expect($preview->paired[explode('[', $path)[0]][0]['choice'])->toBe('delete')
            ->and(conflictsIn($preview))->toBe(['self_link members(referrer_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain($row, Member::class." {$keep->id}", 'kept')
            ->and(conflictsIn($merge->pick($path, Choice::Leave)->preview()))->toBe([]);
    })->with([
        'has-many' => [fn (Reconciliation $r, Shared $shared) => $r->relation('referrals', pairOn: ['name'], shared: $shared), 'referrals[a]'],
        'has-one' => [fn (Reconciliation $r, Shared $shared) => $r->relation('referral', shared: $shared), 'referral'],
    ])->with(['from a pick' => [true], 'from the relation' => [false]]);

    it('stops when the other record is its own paired row to delete', function (bool $pick) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals', pairOn: ['name'], shared: $pick ? Shared::Leave : Shared::Delete));
        $other->update(['referrer_id' => $other->id]);
        Member::create(['name' => 'b', 'referrer_id' => $keep->id]);
        $merge = Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep);
        $merge = $pick ? $merge->pick('referrals[b]', Choice::Delete) : $merge;
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(['self_link members(referrer_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain("row {$other->id} of referrals", Member::class." {$other->id}", 'retired')->not->toContain('[b]')
            ->and(conflictsIn($merge->pick('referrals[b]', Choice::Leave)->preview()))->toBe([]);
    })->with(['from a pick' => [true], 'from the relation' => [false]]);

    it('lets any other paired row be deleted, and a pivot row that links to either record', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals', pairOn: ['name'], shared: Shared::Delete)
            ->relation('friends', shared: Shared::Delete)->ignoreLink('member_links', 'friend_id'));
        foreach ([$keep, $other] as $member) {
            Member::create(['name' => 'c', 'referrer_id' => $member->id]);
            $member->friends()->attach([$keep->id, $other->id]);
        }
        $preview = Reconcile::merge($keep, $other)->preview();
        expect([count($preview->paired['referrals']), count($preview->paired['friends'])])->toBe([1, 2])->and(conflictsIn($preview))->toBe([]);
    });
});

describe('links that go by a double', function () {
    beforeEach(function () {
        Schema::table('customers', fn (Blueprint $table) => $table->double('score')->nullable()->unique());
        [$this->keep, $this->other] = customerPair();
        DB::statement("update customers set score = 0.1234567890123456 where id = {$this->other->id}");
    });

    it('finds the rows behind one', function () {
        DB::statement('create table marks (id integer primary key, customer_score double references customers (score))');
        DB::statement('insert into marks (customer_score) values (0.1234567890123456)');
        expect(conflictsIn(Reconcile::merge($this->keep, $this->other)->pick('score', Choice::Keep)->preview()))->toBe(['unknown_link marks(customer_score) 1']);
    });

    it('finds that a pick would point the kept record at the other one', function () {
        DB::statement('alter table customers add column buddy_score double references customers (score)');
        DB::statement("update customers set buddy_score = score where id = {$this->other->id}");
        $preview = Reconcile::merge($this->keep, $this->other)->pick('score', Choice::Keep)->preview();
        expect(conflictsIn($preview))->toBe(['self_link customers(buddy_score) 1']);
    });
});

describe('a link that a relation covers for one type of row', function () {
    it('finds the rows of every other type', function (Retire $retire, array $conflicts) {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts'), $retire);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe($conflicts)->and(notesIn($preview))->toBe([])
            ->and($preview->conflicts[0]->detail)->toContain(Topic::class." {$other->id}", 'topic_id: 2 ('.Video::class.')', "ignoreLink('topicables', 'topic_id')")->not->toContain(Post::class);
    })->with([
        'marking' => [Retire::Mark, ['unknown_link topicables(topic_id) 2']],
        'deleting' => [Retire::Delete, ['unknown_link topicables(topic_id) 2', 'delete_cascades topicables(topic_id) 2']],
    ]);

    it('is clear once the other type has a relation, or none has rows', function (Retire $retire) {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->relation('videos'), $retire);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);

        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts'), $retire);
        DB::table('topicables')->where('topicable_type', Video::class)->delete();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    })->with(['marking' => [Retire::Mark], 'deleting' => [Retire::Delete]]);

    it('can be ignored, but not deleted', function (Retire $retire, array $conflicts) {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->ignoreLink('topicables', 'topic_id'), $retire);
        $preview = Reconcile::merge($keep, $other)->pick('posts[1]', Choice::Leave)->preview();
        expect(conflictsIn($preview))->toBe($conflicts);
    })->with([
        'marking' => [Retire::Mark, []],
        'deleting' => [Retire::Delete, ['delete_cascades topicables(topic_id) 3']],
    ]);

    it('is covered for every type by a relation that goes without one', function () {
        Topic::resolveRelationUsing('links', fn (Topic $topic) => $topic->belongsToMany(Post::class, 'topicables', 'topic_id', 'topicable_id'));
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('links'));
        DB::table('topicables')->where('topicable_type', Post::class)->delete();
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('counts a row without a type', function () {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->relation('videos'));
        DB::table('topicables')->insert(['topic_id' => $other->id, 'topicable_type' => null, 'topicable_id' => 5]);
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unknown_link topicables(topic_id) 1'])->and($preview->conflicts[0]->detail)->toContain('without a type');
    });

    it('names a few types and never reads them all', function () {
        Relation::morphMap(['clip' => Video::class]);
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts'));
        foreach (['a', 'b', 'c', 'd', 'e'] as $type) {
            DB::table('topicables')->insert(['topic_id' => $other->id, 'topicable_type' => "type-{$type}", 'topicable_id' => 1]);
        }
        $detail = Reconcile::merge($keep, $other)->preview()->conflicts[0]->detail;
        expect($detail)->toContain(': 7 (clip, type-a, type-b, type-c, type-d and more)')->not->toContain('type-e');
    });

    it('counts rows of two types with the same id apart', function () {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->relation('videos'), Retire::Delete);
        $merge = Reconcile::merge($keep, $other)->pick('posts[1]', Choice::Leave)->pick('videos[1]', Choice::Leave);
        expect(conflictsIn($merge->preview()))->toBe(['delete_cascades topicables(topic_id) 2']);
    });
});

describe('a column that is called by a number', function () {
    it('counts with the value that is taken', function () {
        DB::statement('alter table vendors add column "2024" varchar');
        DB::statement('create unique index vendors_year on vendors (region, "2024")');
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
        [$keep, $other, $third] = array_map(fn (string $region): Vendor => Vendor::create(vendorRow(region: $region)), ['south', 'north', 'south']);
        DB::statement("update vendors set \"2024\" = 'x' where id in ({$other->id}, {$third->id})");
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe(['unique_value_held_elsewhere vendors(region,2024) 1']);
    });

    it('sees that it would make the record point at itself', function (string $references) {
        DB::statement("alter table members add column \"2024\" integer {$references}");
        Member::resolveRelationUsing('byYear', fn (Member $member) => $member->hasMany(Member::class, '2024'));
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('byYear'));
        DB::statement("update members set \"2024\" = {$keep->id} where id = {$other->id}");
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toContain('self_link members(2024) 1');
    })->with(['with a foreign key' => ['references members (id)'], 'without one' => ['']]);

    it('gives a relation the value of its own record', function () {
        DB::statement('alter table customers add column "2024" varchar');
        $seen = [];
        Customer::resolveRelationUsing('yearOrders', function (Customer $customer) use (&$seen) {
            $seen[] = $customer->getAttributes()['2024'] ?? null;

            return $customer->hasMany(Order::class);
        });
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('yearOrders'));
        DB::statement("update customers set \"2024\" = 'x'");
        Reconcile::diff($keep->fresh(), $other->fresh());
        expect($seen)->toContain('x');
    });
});

describe('two relations over one table', function () {
    it('compares the picks for a row that two links hold', function (array $choices, int $count, bool $isPivot, bool $hasStringKeys, bool $turned) {
        $add = twoLinks($isPivot, $hasStringKeys);
        [$keep, $other] = customerPair(fn (Reconciliation $r) => nameLinks($r, ['owned', 'given'], $isPivot, $turned));
        // A row pairs, and so can be deleted, where the kept record has one like it.
        if (in_array(Choice::Delete, $choices, true)) {
            $add($choices[0] === Choice::Delete ? $keep->id : null, $choices[1] === Choice::Delete ? $keep->id : null, 2);
        }
        $add($other->id, $other->id, 1);
        $merge = Reconcile::merge($keep, $other)
            ->pick(linkPath('owned', $isPivot, $hasStringKeys), $choices[0])->pick(linkPath('given', $isPivot, $hasStringKeys), $choices[1]);
        $columns = $turned ? 'giver_id,owner_id' : 'owner_id,giver_id';
        $table = $isPivot ? 'customer_parcel' : 'parcels';
        expect(conflictsIn($merge->preview()))->toBe($count === 0 ? [] : ["relations_disagree {$table}({$columns}) {$count}"]);
    })->with([
        'deleted and moves' => [[Choice::Delete, Choice::Take], 1],
        'moves and deleted' => [[Choice::Take, Choice::Delete], 1],
        'deleted and stays' => [[Choice::Delete, Choice::Leave], 1],
        'stays and deleted' => [[Choice::Leave, Choice::Delete], 1],
        'both deleted' => [[Choice::Delete, Choice::Delete], 0],
        'both stay' => [[Choice::Leave, Choice::Leave], 0],
        'both move' => [[Choice::Take, Choice::Take], 0],
        'moves and stays' => [[Choice::Take, Choice::Leave], 0],
    ])->with('rows and keys')->with('naming order');

    it('compares the picks for a row that two relations hold by the same link', function (array $choices, int $count, bool $isPivot, bool $hasStringKeys, bool $turned) {
        $add = twoLinks($isPivot, $hasStringKeys);
        [$keep, $other] = customerPair(fn (Reconciliation $r) => nameLinks($r, ['owned', 'alsoOwned'], $isPivot, $turned));
        in_array(Choice::Delete, $choices, true) ? $add($keep->id, null, 2) : null;
        $add($other->id, null, 1);
        $merge = Reconcile::merge($keep, $other)
            ->pick(linkPath('owned', $isPivot, $hasStringKeys), $choices[0])->pick(linkPath('alsoOwned', $isPivot, $hasStringKeys), $choices[1]);
        $table = $isPivot ? 'customer_parcel' : 'parcels';
        expect(conflictsIn($merge->preview()))->toBe($count === 0 ? [] : ["relations_disagree {$table}(owner_id) {$count}"]);
    })->with([
        'deleted and stays' => [[Choice::Delete, Choice::Leave], 1],
        'moves and stays' => [[Choice::Take, Choice::Leave], 1],
        'both deleted' => [[Choice::Delete, Choice::Delete], 0],
        'both move' => [[Choice::Take, Choice::Take], 0],
        'both stay' => [[Choice::Leave, Choice::Leave], 0],
    ])->with('rows and keys')->with('naming order');

    it('stops when a row would be deleted that the kept record holds by another link', function (bool $isPivot, bool $hasStringKeys, bool $turned) {
        $add = twoLinks($isPivot, $hasStringKeys);
        $names = ['owned', 'given'];
        [$keep, $other] = customerPair(function (Reconciliation $r) use (&$names, $isPivot, $turned) {
            nameLinks($r, $names, $isPivot, $turned);
        });
        $add($keep->id, null, 2);
        $add($other->id, $keep->id, 1);
        $merge = Reconcile::merge($keep, $other);
        $deletes = $merge->pick(linkPath('owned', $isPivot, $hasStringKeys), Choice::Delete);
        $table = $isPivot ? 'customer_parcel' : 'parcels';
        $conflicts = $deletes->preview()->conflicts;
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($deletes->preview()))->toBe(["relations_disagree {$table}(owner_id,giver_id) 1"])
            ->and($conflicts[0]->detail)->toContain('owned', Customer::class." {$keep->id}", 'through given', 'Pick leave');

        // A relation that isn't named doesn't count.
        $names = ['owned'];
        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick(linkPath('owned', $isPivot, $hasStringKeys), Choice::Delete)->preview()))->toBe([]);
    })->with('rows and keys')->with('naming order');

    it('lets a row move that the kept record holds by another link', function (bool $isPivot, bool $hasStringKeys) {
        $add = twoLinks($isPivot, $hasStringKeys);
        [$keep, $other] = customerPair(fn (Reconciliation $r) => nameLinks($r, ['owned', 'given'], $isPivot, false));
        $add($other->id, $keep->id, 1);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    })->with('rows and keys');

    it('tells the rows of two tables with the same columns apart', function () {
        $add = twoLinks(isPivot: true, hasStringKeys: false);
        Customer::resolveRelationUsing('given', fn (Customer $customer) => $customer->hasMany(Parcel::class, 'giver_id'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('owned', shared: Shared::Delete)->relation('given'));
        $add($keep->id, null, 1);
        $add($other->id, $keep->id, 1);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('counts only the deleted rows that the kept record holds by another link, of its own type', function () {
        Schema::table('comments', fn (Blueprint $table) => $table->nullableMorphs('author'));
        Customer::resolveRelationUsing('written', fn (Customer $customer) => $customer->morphMany(Comment::class, 'author'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('comments', ['body'], Shared::Delete)->relation('written'));
        $row = fn (Customer $customer, string $body, ?string $type) => DB::table('comments')->insert([
            'commentable_type' => Customer::class, 'commentable_id' => $customer->id, 'body' => $body, 'author_type' => $type, 'author_id' => $keep->id,
        ]);
        foreach (['a', 'b', 'c'] as $body) {
            $row($keep, $body, null);
        }
        $row($other, 'a', Customer::class);
        $row($other, 'b', Tag::class);
        $row($other, 'c', Customer::class);
        $row($other, 'moves', Customer::class);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['relations_disagree comments(commentable_id,author_id) 2'])
            ->and(conflictsIn($merge->pick('comments[c]', Choice::Leave)->preview()))->toBe(['relations_disagree comments(commentable_id,author_id) 1']);
    });

    it('tells rows of two types apart, also when they have the same id', function (string $stays) {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->relation('videos'));
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick($stays, Choice::Leave)->preview()))->toBe([]);
    })->with(['the post stays' => ['posts[1]'], 'the video stays' => ['videos[1]']]);

    it('stops when both hold the same rows and the picks for them differ', function () {
        Customer::resolveRelationUsing('allOrders', fn (Customer $customer) => $customer->hasMany(Order::class));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->relation('allOrders'));
        [$one, $two] = $other->orders()->createMany([['status' => 'a'], ['status' => 'b']])->all();
        $merge = Reconcile::merge($keep, $other);
        $differs = $merge->pick("orders[{$one->id}]", Choice::Leave);
        $preview = $differs->preview();
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($preview))->toBe(['relations_disagree orders(customer_id) 1'])
            ->and($preview->conflicts[0]->detail)->toContain('orders and allOrders', Customer::class." {$other->id}")
            ->and(conflictsIn($differs->pick("allOrders[{$two->id}]", Choice::Leave)->preview()))->toBe(['relations_disagree orders(customer_id) 2'])
            ->and(conflictsIn($differs->pick("allOrders[{$one->id}]", Choice::Leave)->preview()))->toBe([]);
    });

    it('compares what happens to a row, not what it is called', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('profile')->relation('profiles'));
        Customer::resolveRelationUsing('profiles', fn (Customer $customer) => $customer->hasMany(Profile::class));
        Schema::drop('profiles');
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained();
            $table->text('bio')->nullable();
        });
        [, $row] = [$keep->profile()->create(['bio' => 'x']), $other->profile()->create(['bio' => 'y'])];
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe(['relations_disagree profiles(customer_id) 1'])
            ->and(conflictsIn($merge->pick("profiles[{$row->id}]", Choice::Leave)->preview()))->toBe([]);
    });

    it('stops when the rows have another key in each, unless they all move', function (string $type, int|string $first, int|string $second, bool $turned) {
        Schema::table('customer_tag', fn (Blueprint $table) => $table->addColumn($type, 'id')->nullable());
        Customer::resolveRelationUsing('tagLinks', fn (Customer $customer) => $customer->hasMany(CastTag::class));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $turned ? $r->relation('tags')->relation('tagLinks') : $r->relation('tagLinks')->relation('tags'));
        [$one, $two] = [Tag::create(['name' => 'x']), Tag::create(['name' => 'y'])];
        DB::table('customer_tag')->insert([['id' => $first, 'customer_id' => $other->id, 'tag_id' => $one->id], ['id' => $second, 'customer_id' => $other->id, 'tag_id' => $two->id]]);
        $merge = Reconcile::merge($keep, $other);
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($merge->pick("tagLinks[{$first}]", Choice::Leave)->pick("tags[{$one->id}]", Choice::Leave)->preview()))->toBe(['relations_disagree customer_tag(customer_id) 2']);
    })->with(['integer keys' => ['integer', 1, 2], 'string keys' => ['string', '01AB', '01CD']])->with('naming order');

    it('does not take a key of one pivot for a key of another', function () {
        Schema::table('customer_tag', fn (Blueprint $table) => $table->foreignId('label_id')->nullable()->constrained());
        Customer::resolveRelationUsing('tagLabels', fn (Customer $customer) => $customer->belongsToMany(Label::class, 'customer_tag'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('tags')->relation('tagLabels'));
        foreach (['x', 'y'] as $name) {
            [Tag::create(['name' => $name]), Label::create(['name' => $name])];
        }
        DB::table('customer_tag')->insert([['customer_id' => $other->id, 'tag_id' => 1, 'label_id' => 2], ['customer_id' => $other->id, 'tag_id' => 2, 'label_id' => 1]]);
        $merge = Reconcile::merge($keep, $other);
        // Both picks say 1, and each is about the other row.
        expect(conflictsIn($merge->preview()))->toBe([])
            ->and(conflictsIn($merge->pick('tags[1]', Choice::Leave)->pick('tagLabels[1]', Choice::Leave)->preview()))->toBe(['relations_disagree customer_tag(customer_id) 2']);
    });

    it('stops when a row is deleted by one of its links and not by the other', function (Choice $address, Choice $billed, array $conflicts) {
        Schema::table('addresses', fn (Blueprint $table) => $table->foreignId('billed_id')->nullable()->constrained('customers'));
        Customer::resolveRelationUsing('billed', fn (Customer $customer) => $customer->hasMany(Address::class, 'billed_id'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1'])->relation('billed', pairOn: ['line_1']));
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x', 'billed_id' => $keep->id]);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x', 'billed_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other)->pick('addresses[Main 1]', $address)->pick('billed[Main 1]', $billed);
        expect(conflictsIn($merge->preview()))->toBe($conflicts);
    })->with([
        'the first deletes' => [Choice::Delete, Choice::Leave, ['relations_disagree addresses(customer_id,billed_id) 1']],
        'the second deletes' => [Choice::Leave, Choice::Delete, ['relations_disagree addresses(customer_id,billed_id) 1']],
        'both delete' => [Choice::Delete, Choice::Delete, []],
        'neither deletes' => [Choice::Leave, Choice::Leave, []],
    ]);

    it('stops when a row is deleted by one of its links and moves by the other', function (bool $turned) {
        Schema::table('addresses', fn (Blueprint $table) => $table->foreignId('billed_id')->nullable()->constrained('customers'));
        Customer::resolveRelationUsing('billed', fn (Customer $customer) => $customer->hasMany(Address::class, 'billed_id'));
        $relations = ['addresses' => ['line_1'], 'billed' => null];
        [$keep, $other] = customerPair(function (Reconciliation $r) use ($relations, $turned) {
            foreach ($turned ? array_reverse($relations) : $relations as $name => $pairOn) {
                $r->relation($name, $pairOn, Shared::Delete);
            }
        });
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $row = $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x', 'billed_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other);
        $columns = $turned ? 'billed_id,customer_id' : 'customer_id,billed_id';
        expect(conflictsIn($merge->preview()))->toBe(["relations_disagree addresses({$columns}) 1"])
            ->and($merge->preview()->conflicts[0]->detail)->toContain($turned ? 'billed and addresses' : 'addresses and billed', 'Pick leave where it would be deleted')->not->toContain('the same pick')
            // It may move by one column and stay by the other.
            ->and(conflictsIn($merge->pick('addresses[Main 1]', Choice::Leave)->preview()))->toBe([])
            ->and(conflictsIn($merge->pick("billed[{$row->id}]", Choice::Leave)->preview()))->toBe(["relations_disagree addresses({$columns}) 1"]);
    })->with(['named first' => [false], 'named last' => [true]]);

    it('stops when the picks differ for a row that one relation reaches by its type and the other without', function () {
        Customer::resolveRelationUsing('untypedComments', fn (Customer $customer) => $customer->hasMany(Comment::class, 'commentable_id'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('comments')->relation('untypedComments'));
        $comment = $other->comments()->create(['body' => 'hi']);
        $preview = Reconcile::merge($keep, $other)->pick("untypedComments[{$comment->id}]", Choice::Leave)->preview();
        expect(conflictsIn($preview))->toBe(['relations_disagree comments(commentable_id) 1'])->and($preview->conflicts[0]->detail)->toContain('the same pick');
    });

    it('finds a pivot row that one of its links deletes and the other does not', function (Choice $given, array $conflicts) {
        Customer::resolveRelationUsing('givenTags', fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'customer_tag', 'giver_id'));
        Schema::table('customer_tag', fn (Blueprint $table) => $table->foreignId('giver_id')->nullable()->constrained('customers'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('tags', shared: Shared::Delete)->relation('givenTags'));
        [$shared, $own] = [Tag::create(['name' => 'x']), Tag::create(['name' => 'y'])];
        DB::table('customer_tag')->insert([
            ['customer_id' => $keep->id, 'tag_id' => $shared->id, 'giver_id' => null],
            ['customer_id' => $other->id, 'tag_id' => $shared->id, 'giver_id' => $other->id],
            ['customer_id' => $other->id, 'tag_id' => $own->id, 'giver_id' => $other->id],
        ]);
        $merge = Reconcile::merge($keep, $other)->pick("givenTags[{$shared->id}]", $given);
        expect(conflictsIn($merge->preview()))->toBe($conflicts)
            ->and(conflictsIn($merge->pick("tags[{$shared->id}]", Choice::Leave)->preview()))->toBe([]);
    })->with([
        'moves' => [Choice::Take, ['relations_disagree customer_tag(customer_id,giver_id) 1']],
        'stays' => [Choice::Leave, ['relations_disagree customer_tag(customer_id,giver_id) 1']],
    ]);

    it('does not compare rows of two tables, or two rows of a pivot', function () {
        Customer::resolveRelationUsing('givenTags', fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'customer_tag', 'giver_id'));
        Schema::table('customer_tag', fn (Blueprint $table) => $table->foreignId('giver_id')->nullable()->constrained('customers'));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->relation('addresses')
            ->relation('tags', shared: Shared::Delete)->relation('givenTags'));
        DB::table('orders')->insert(['id' => 5, 'customer_id' => $other->id, 'status' => 'a']);
        DB::table('addresses')->insert(['id' => 5, 'customer_id' => $other->id, 'line_1' => 'a', 'city' => 'x']);
        $tag = Tag::create(['name' => 'x']);
        $third = Customer::create(['name' => 'c']);
        // The tag the other record has and the tag it gave are two rows.
        DB::table('customer_tag')->insert([
            ['customer_id' => $keep->id, 'tag_id' => $tag->id, 'giver_id' => null],
            ['customer_id' => $other->id, 'tag_id' => $tag->id, 'giver_id' => null],
            ['customer_id' => $third->id, 'tag_id' => $tag->id, 'giver_id' => $other->id],
        ]);
        $merge = Reconcile::merge($keep, $other)->pick('orders[5]', Choice::Leave)->pick("givenTags[{$tag->id}]", Choice::Leave);
        expect($merge->choice("tags[{$tag->id}]"))->toBe(Choice::Delete)->and(conflictsIn($merge->preview()))->toBe([]);
    });
});

describe('paired rows that are only soft-deleted', function () {
    it('counts them as still pointing at a record that is deleted', function (string $onDelete, string $kind, bool $pick) {
        Schema::drop('orders');
        DB::statement("create table orders (id integer primary key, customer_id integer references customers (id) on delete {$onDelete}, status varchar, archived integer default 0, deleted_at datetime, created_at datetime, updated_at datetime)");
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->retire(Retire::Delete)
            ->relation('orders', pairOn: ['status'], shared: $pick ? Shared::Leave : Shared::Delete));
        $keep->orders()->createMany([['status' => 'open'], ['status' => 'paid']]);
        $other->orders()->createMany([['status' => 'open'], ['status' => 'paid']]);
        $merge = Reconcile::merge($keep, $other);
        // From a pick one row stays and one is deleted: both are counted, each once.
        $merge = $pick ? $merge->pick('orders[open]', Choice::Delete) : $merge;
        $preview = $merge->preview();
        expect(conflictsIn($preview))->toBe(["{$kind} orders(customer_id) 2"])->and($preview->conflicts[0]->detail)->toContain('soft-deleted');
    })->with([
        'cascade' => ['cascade', 'delete_cascades'],
        'set null' => ['set null', 'delete_nullifies'],
        'restrict' => ['restrict', 'delete_blocked'],
    ])->with(['from a pick' => [true], 'from the relation' => [false]]);

    it('counts one from a has-one', function () {
        Customer::resolveRelationUsing('onlyOrder', fn (Customer $customer) => $customer->hasOne(Order::class));
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('onlyOrder'));
        $keep->orders()->create(['status' => 'open']);
        $other->orders()->create(['status' => 'paid']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->pick('onlyOrder', Choice::Delete)->preview()))->toBe(['delete_blocked orders(customer_id) 1']);
    });

    it('does not count rows that are really gone: no soft deletes, or a pivot table', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->retire(Retire::Delete)
            ->relation('addresses', pairOn: ['line_1'], shared: Shared::Delete)->relation('tags', shared: Shared::Delete)->relation('profile', shared: Shared::Delete));
        $tag = Tag::create(['name' => 'x']);
        foreach ([$keep, $other] as $customer) {
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
            $customer->tags()->attach($tag);
            $customer->profile()->create(['bio' => 'x']);
        }
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });

    it('lets them point at a record that is kept as retired', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders', pairOn: ['status'], shared: Shared::Delete));
        $keep->orders()->create(['status' => 'open']);
        $other->orders()->create(['status' => 'open']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });
});

describe('a relation on another column', function () {
    it('refuses to merge over it, and still compares', function (Closure $make, string $relation, string $column) {
        [$keep, $other] = $make();
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(function (CannotMerge $e) use ($keep, $other, $relation, $column) {
            expect($e->getMessage())->toContain($keep::class." {$keep->id}", $other::class." {$other->id}", $relation, $column)->not->toContain('K-1');
        })->and(Reconcile::diff($keep, $other))->toBeInstanceOf(ChangeSet::class);
    })->with([
        'has-many' => [fn () => twoMembers(fn (Reconciliation $r) => $r->relation('badges'), ['code' => 'K-1']), 'badges', 'code'],
        'belongs-to-many' => [fn () => twoMembers(fn (Reconciliation $r) => $r->relation('tagsByCode'), ['code' => '1'], ['code' => '2']), 'tagsByCode', 'code'],
    ]);
});

describe('the preview', function () {
    it('turns conflicts and notes into plain arrays', function () {
        $conflict = new Conflict(ConflictKind::UniqueClash, 'addresses', ['customer_id', 'line_1'], 2, 'why');
        $preview = new MergePreview(new ChangeSet([]), [], [], [], [], [$conflict], [new Note('invoices', 'customer_id')], ['email' => 'a@x.nl']);
        expect(array_slice($preview->toArray(), -3))->toBe([
            'conflicts' => [['kind' => 'unique_clash', 'table' => 'addresses', 'columns' => ['customer_id', 'line_1'], 'count' => 2, 'detail' => 'why']],
            'notes' => [['table' => 'invoices', 'column' => 'customer_id']],
            'uniqueMoves' => ['email' => 'a@x.nl'],
        ]);
    });

    it('reads everything where it was written, not from a replica that lags', function () {
        Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('contacts')->ignoreLink('vendor_files', 'vendor_id');
        Schema::table('vendor_contacts', fn (Blueprint $table) => $table->unique(['vendor_id', 'name']));
        [$keep, $other] = [Vendor::create(vendorRow(slug: 'kept')), Vendor::create(vendorRow(slug: 'acme'))];
        $keep->contacts()->create(['name' => 'c']);
        $other->contacts()->create(['name' => 'c']);
        $other->files()->create();
        DB::connection()->setReadPdo(new PDO('sqlite::memory:'));

        try {
            $preview = Reconcile::merge($keep, $other)->pick('slug', Choice::Take)->preview();
        } finally {
            DB::connection()->setReadPdo(null);
        }

        expect(conflictsIn($preview))->toBe(['delete_blocked vendor_files(vendor_id) 1', 'unique_clash vendor_contacts(vendor_id,name) 1', 'unique_value_cannot_clear vendors(slug) 1']);
    });

    it('looks for a link to itself where it was written', function () {
        [$keep, $other] = twoMembers();
        $other->update(['referrer_id' => $keep->id]);
        DB::connection()->setReadPdo(new PDO('sqlite::memory:'));

        try {
            $preview = Reconcile::merge($keep, $other)->preview();
        } finally {
            DB::connection()->setReadPdo(null);
        }

        expect(conflictsIn($preview))->toBe(['self_link members(referrer_id) 1']);
    });

    it('looks on the connection of the records, not on the default one', function () {
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $migration = dirname(__DIR__, 2).'/database/migrations/2026_12_14_000000_create_fixture_tables.php';
        DB::usingConnection('second', fn () => (require $migration)->up());
        Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses');
        [$keep, $other] = DB::usingConnection('second', function () {
            [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'email' => 'a@x.nl'])];
            $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
            $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
            $other->invoices()->create();

            return [$keep->setConnection('second'), $other->setConnection('second')];
        });
        $preview = Reconcile::merge($keep, $other)->preview();
        expect(conflictsIn($preview))->toBe(['unknown_link invoices(customer_id) 1', 'unique_clash addresses(customer_id,line_1) 1'])
            ->and($preview->uniqueMoves)->toBe(['email' => 'a@x.nl']);
    });

    it('goes by the settings the plan was made with', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('orders')->ignoreLink('invoices', 'customer_id'));
        $other->orders()->create(['status' => 'open']);
        $other->invoices()->create();
        $merge = Reconcile::merge($keep, $other);
        Customer::$configure = null;
        app()->forgetScopedInstances();
        expect(conflictsIn($merge->preview()))->toBe([])->and($merge->preview()->moving)->toHaveKey('orders');
    });

    it('deletes a paired row without a clash', function () {
        [$keep, $other] = customerPair(fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1'], shared: Shared::Delete));
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'y']);
        expect(conflictsIn(Reconcile::merge($keep, $other)->preview()))->toBe([]);
    });
});
