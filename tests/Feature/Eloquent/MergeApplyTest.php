<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\PickPolicy;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Eloquent\ConflictKind;
use IonDonos\Reconcile\Eloquent\ModelMerge;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Eloquent\RecordsMerged;
use IonDonos\Reconcile\Eloquent\Retire;
use IonDonos\Reconcile\Eloquent\Shared;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Exceptions\CannotMerge;
use IonDonos\Reconcile\Exceptions\MergeBlocked;
use IonDonos\Reconcile\Exceptions\StaleMerge;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Models\Account;
use IonDonos\Reconcile\Tests\Fixtures\Models\Address;
use IonDonos\Reconcile\Tests\Fixtures\Models\CastTag;
use IonDonos\Reconcile\Tests\Fixtures\Models\Comment;
use IonDonos\Reconcile\Tests\Fixtures\Models\Customer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Game;
use IonDonos\Reconcile\Tests\Fixtures\Models\Invoice;
use IonDonos\Reconcile\Tests\Fixtures\Models\Label;
use IonDonos\Reconcile\Tests\Fixtures\Models\Member;
use IonDonos\Reconcile\Tests\Fixtures\Models\Order;
use IonDonos\Reconcile\Tests\Fixtures\Models\Parcel;
use IonDonos\Reconcile\Tests\Fixtures\Models\Profile;
use IonDonos\Reconcile\Tests\Fixtures\Models\ScoredCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Tag;
use IonDonos\Reconcile\Tests\Fixtures\Models\TimedCustomer;
use IonDonos\Reconcile\Tests\Fixtures\Models\Vendor;

beforeEach(fn () => Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('tags')
    ->relation('addresses', pairOn: ['line_1'])->relation('profile')->relation('comments')->relation('avatar')->relation('labels'));

/**
 * @param  array<string, mixed>  $keep
 * @param  array<string, mixed>  $other
 * @return array{Customer, Customer}
 */
function storedCustomers(?Closure $configure = null, array $keep = [], array $other = []): array
{
    Customer::$configure = $configure ?? Customer::$configure;

    return [Customer::create(['name' => 'a', ...$keep])->fresh(), Customer::create(['name' => 'b', ...$other])->fresh()];
}

/**
 * @param  array<string, mixed>  $keep
 * @param  array<string, mixed>  $other
 * @return array{Vendor, Vendor}
 */
function twoVendors(array $keep, array $other, ?Closure $configure = null): array
{
    Vendor::$configure = $configure ?? fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');

    return [Vendor::create([...vendorRow(), ...$keep]), Vendor::create([...vendorRow(), ...$other])];
}

/**
 * Leaves a column out of `select *`, as MySQL does with an invisible one. A query that names it still gets it, unless
 * nothing may.
 */
function leaveOut(string $table, string $column, bool $alsoByName = false): void
{
    $visible = array_values(array_diff(Schema::getColumnListing($table), [$column]));
    DB::connection()->setQueryGrammar(new class(DB::connection(), $table, $column, $visible, $alsoByName) extends SQLiteGrammar
    {
        /**
         * @param  list<string>  $visible
         */
        public function __construct(Connection $connection, private string $table, private string $column, private array $visible, private bool $alsoByName)
        {
            parent::__construct($connection);
        }

        protected function compileColumns(Builder $query, $columns): ?string
        {
            if ($query->from === $this->table) {
                $columns = $columns === ['*'] ? $this->visible : $columns;
                $columns = $this->alsoByName ? array_filter($columns, fn ($column) => $this->wrap($column) !== $this->wrap($this->column)) : $columns;
            }

            return parent::compileColumns($query, $columns);
        }
    });
}

it('moves each kind of relation to the kept record', function (Closure $give, Closure $holder) {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $give($other);
    Reconcile::merge($keep, $other)->apply();
    expect($holder($keep))->toBe(1)->and($holder($other))->toBe(0);
})->with([
    'has-many' => [fn ($c) => $c->orders()->create(['status' => 'open']), fn ($c) => $c->orders()->count()],
    'has-one' => [fn ($c) => $c->profile()->create(['bio' => 'x']), fn ($c) => $c->profile()->count()],
    'morph-many' => [fn ($c) => $c->comments()->create(['body' => 'hi']), fn ($c) => $c->comments()->count()],
    'morph-one' => [fn ($c) => $c->avatar()->create(['path' => 'a.png']), fn ($c) => $c->avatar()->count()],
    'belongs-to-many' => [fn ($c) => $c->tags()->attach(Tag::create(['name' => 'x'])), fn ($c) => $c->tags()->count()],
    'morph-to-many' => [fn ($c) => $c->labels()->attach(Label::create(['name' => 'x'])), fn ($c) => $c->labels()->count()],
]);

it('writes fields, moves a unique value and moves every row, hidden ones included', function () {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'email' => ' a@x.nl'])];
    $orders = $other->orders()->createMany([['status' => 'open'], ['status' => 'old', 'archived' => true]]);
    $orders[0]->delete();
    $result = Reconcile::merge($keep, $other)->apply();
    expect($keep->fresh()->getRawOriginal('email'))->toBe(' a@x.nl')
        ->and(Customer::withTrashed()->find($other->id)->email)->toBeNull()
        ->and(Order::withoutGlobalScopes()->withTrashed()->where('customer_id', $keep->id)->pluck('id')->sort()->values()->all())->toBe($orders->pluck('id')->sort()->values()->all())
        ->and($result->uniqueValuesMoved)->toBe(['email' => ' a@x.nl'])
        ->and($other->fresh()->trashed())->toBeTrue();
});

it('moves pivot rows with their columns and leaves shared ones, or deletes them', function (Shared $shared, int $leftOnOther) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('tags', shared: $shared);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    [$t1, $t2] = [Tag::create(['name' => 'x']), Tag::create(['name' => 'y'])];
    $keep->tags()->attach($t1, ['role' => 'buyer']);
    $other->tags()->attach([$t1->id => ['role' => 'owner'], $t2->id => ['role' => 'payer']]);
    Reconcile::merge($keep, $other)->apply();
    expect(DB::table('customer_tag')->where(['customer_id' => $keep->id, 'tag_id' => $t2->id])->value('role'))->toBe('payer')
        ->and(DB::table('customer_tag')->where('customer_id', $other->id)->count())->toBe($leftOnOther);
})->with([[Shared::Leave, 1], [Shared::Delete, 0]]);

it('deletes paired rows on a composite key and a has-one when asked', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('addresses', pairOn: ['line_1', 'city'], shared: Shared::Delete)
        ->relation('profile', shared: Shared::Delete);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'Gouda']);
    $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'Gouda']);
    $keep->profile()->create(['bio' => 'x']);
    $other->profile()->create(['bio' => 'y']);
    $result = Reconcile::merge($keep, $other)->apply();
    expect($other->addresses()->count())->toBe(0)->and($other->profile()->count())->toBe(0)
        ->and($keep->addresses()->count())->toBe(1)->and($keep->profile->bio)->toBe('x')
        ->and(array_keys($result->deleted))->toBe(['addresses', 'profile']);
});

it('leaves a row picked to stay, and records why', function () {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $order = $other->orders()->create(['status' => 'open']);
    $result = Reconcile::merge($keep, $other)->pick("orders[{$order->id}]", Choice::Leave)->apply();
    expect($order->fresh()->customer_id)->toBe($other->id)
        ->and($result->leftBehind['orders'])->toBe([['key' => (string) $order->id, 'reason' => 'picked']]);
});

it('stops a stale merge and writes nothing', function (Closure $change) {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'phone' => '06'])];
    $merge = Reconcile::merge($keep, $other);
    $change($other);
    expect(fn () => $merge->apply())->toThrow(StaleMerge::class)
        ->and($keep->fresh()->phone)->toBeNull();
})->with([
    'a related row added' => [fn ($other) => $other->orders()->create(['status' => 'open'])],
    'a field changed' => [fn ($other) => $other->update(['phone' => '07'])],
]);

it('applies a plan from an array in a later request', function () {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'phone' => '06'])];
    $data = json_decode(json_encode(Reconcile::merge($keep, $other)->pick('phone', Choice::Keep)->toArray()), true);
    ModelMerge::fromArray($data)->apply();
    expect($keep->fresh()->phone)->toBeNull()->and($other->fresh()->trashed())->toBeTrue();
});

it('stops a stale merge applied from an array in a later request', function () {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $data = Reconcile::merge($keep, $other)->toArray();
    $other->update(['name' => 'c']);
    ModelMerge::fromArray($data)->apply();
})->throws(StaleMerge::class);

it('refuses to apply a blocked merge', function () {
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    Invoice::create(['customer_id' => $other->id]);
    Reconcile::merge($keep, $other)->apply();
})->throws(MergeBlocked::class, 'invoices');

it('rolls everything back when a step fails', function () {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('orders', rowByRow: true);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b', 'phone' => '06'])];
    $order = $other->orders()->create(['status' => 'open']);
    Order::saving(fn () => throw new RuntimeException('boom'));
    expect(fn () => Reconcile::merge($keep, $other)->apply())->toThrow(RuntimeException::class, 'boom')
        ->and($keep->fresh()->phone)->toBeNull()->and($order->fresh()->customer_id)->toBe($other->id)
        ->and($other->fresh()->trashed())->toBeFalse();
});

it('fires model events only when saving row by row', function (bool $rowByRow, int $saves) {
    Customer::$configure = fn (Reconciliation $r) => $r->relation('orders', rowByRow: $rowByRow);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $other->orders()->createMany([['status' => 'a'], ['status' => 'b']]);
    $count = 0;
    Order::saved(function () use (&$count) {
        $count++;
    });
    Reconcile::merge($keep, $other)->apply();
    expect($count)->toBe($saves);
})->with([[false, 0], [true, 2]]);

it('retires by marking when there are no soft deletes, so the merge cannot run twice', function () {
    Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id');
    [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
    Reconcile::merge($keep, $other)->apply();
    expect($other->fresh()->merged_into_id)->toBe($keep->id)
        ->and(fn () => Reconcile::merge($keep, $other->fresh()))->toThrow(CannotMerge::class, 'retired');
});

it('retires by deleting when the model says so', function () {
    Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Delete);
    [$keep, $other] = [Vendor::create(vendorRow()), Vendor::create(vendorRow())];
    $result = Reconcile::merge($keep, $other)->apply();
    expect(Vendor::find($other->id))->toBeNull()->and($result->retired)->toBe(Retire::Delete);
});

it('fires RecordsMerged once, after the commit', function () {
    Event::fake([RecordsMerged::class]);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    DB::transaction(function () use ($keep, $other) {
        Reconcile::merge($keep, $other)->apply();
        Event::assertNotDispatched(RecordsMerged::class);
    });
    Event::assertDispatchedTimes(RecordsMerged::class, 1);
});

it('merges models with string keys under a custom name', function () {  // Review Focus 2
    Account::$configure = fn (Reconciliation $r) => $r->relation('entries')->retire(Retire::Mark, 'merged_into_id');
    [$keep, $other] = [Account::create(['name' => 'a']), Account::create(['name' => 'b'])];
    $entry = $other->entries()->create(['amount' => 5]);
    $result = Reconcile::merge($keep, $other)->apply();
    expect($entry->fresh()->account_code)->toBe($keep->code)
        ->and($result->keptKey)->toBe($keep->code)->and($result->moved['entries'])->toBe([(string) $entry->id]);
});

it('moves morph rows stored under a morph map alias', function () {  // Review Focus 3
    Relation::enforceMorphMap(['customer' => Customer::class, 'tag' => Tag::class]);
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    $comment = $other->comments()->create(['body' => 'hi']);
    Reconcile::merge($keep, $other)->apply();
    expect($comment->fresh()->commentable_id)->toBe($keep->id)->and($comment->fresh()->commentable_type)->toBe('customer');
});

it('moves thousands of rows in one statement', function () {  // Review Focus 4
    [$keep, $other] = [Customer::create(['name' => 'a']), Customer::create(['name' => 'b'])];
    Order::insert(array_fill(0, 2000, ['customer_id' => $other->id, 'status' => 'open']));
    DB::enableQueryLog();
    Reconcile::merge($keep, $other)->apply();
    expect(Order::withoutGlobalScopes()->where('customer_id', $keep->id)->count())->toBe(2000)
        ->and(collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'update "orders"'))->count())->toBe(1);
});

/**
 * Two customers with rows in a table `prefs`, and a third one with the row "x 3". The key of their model isn't unique.
 *
 * @param  list<string>  $keep  the labels of rows that are called x
 * @param  list<string>  $other
 * @return array{Customer, Customer, Customer}
 */
function customersWithPrefs(string $key, array $keep, array $other, bool $rowByRow, bool $hasThird = false, bool $inCapitals = false): array
{
    Schema::create('prefs', function (Blueprint $table) {
        $table->foreignId('customer_id')->constrained();
        $table->string('name')->collation('nocase');
        $table->string('label');
    });
    $byName = new class extends Model
    {
        public $incrementing = false;

        public $timestamps = false;

        protected $table = 'prefs';

        protected $primaryKey = 'name';

        protected $keyType = 'string';
    };
    $byCustomer = new class extends Model
    {
        public $incrementing = false;

        public $timestamps = false;

        protected $table = 'prefs';

        protected $primaryKey = 'customer_id';
    };
    $class = $key === 'name' ? $byName::class : $byCustomer::class;
    Customer::resolveRelationUsing('prefs', fn (Customer $customer) => $customer->hasMany($class, 'customer_id'));
    $two = storedCustomers(fn (Reconciliation $r) => $r->relation('prefs', ['label'], rowByRow: $rowByRow));
    $three = [...$two, Customer::create(['name' => 'c'])];

    foreach ([$keep, $other, $hasThird ? ['3'] : []] as $i => $labels) {
        foreach ($labels as $label) {
            DB::table('prefs')->insert(['customer_id' => $three[$i]->id, 'name' => $i === 0 && $inCapitals ? 'X' : 'x', 'label' => $label]);
        }
    }

    return $three;
}

/**
 * Two customers, where the other one has passport 2 and holds it and passport 3 as well. A passport goes by its customer.
 *
 * @param  list<string>  $names
 * @return array{Customer, Customer, Customer}
 */
function customersWithPassports(array $names, bool $rowByRow, Retire $retire): array
{
    Schema::create('passports', function (Blueprint $table) {
        $table->foreignId('customer_id')->primary()->constrained();
        $table->foreignId('holder_id')->nullable()->constrained('customers');
    });
    $passport = new class extends Model
    {
        public $incrementing = false;

        public $timestamps = false;

        protected $table = 'passports';

        protected $primaryKey = 'customer_id';
    };
    Customer::resolveRelationUsing('passport', fn (Customer $customer) => $customer->hasOne($passport::class, 'customer_id'));
    Customer::resolveRelationUsing('held', fn (Customer $customer) => $customer->hasMany($passport::class, 'holder_id'));
    [$keep, $other] = storedCustomers(function (Reconciliation $r) use ($names, $rowByRow, $retire): void {
        $r->retire($retire);
        array_map(fn (string $name) => $r->relation($name, rowByRow: $rowByRow), $names);
    });
    $third = Customer::create(['name' => 'c']);
    DB::table('passports')->insert([['customer_id' => $other->id, 'holder_id' => $other->id], ['customer_id' => $third->id, 'holder_id' => $other->id]]);

    return [$keep, $other, $third];
}

/**
 * A relation over the own table, whose model goes by another column than the record does.
 */
function referralsBy(string $column): void
{
    $byCode = new class extends Model
    {
        public $timestamps = false;

        protected $table = 'members';

        protected $primaryKey = 'code';

        protected $keyType = 'string';
    };
    $byRegion = new class extends Model
    {
        public $timestamps = false;

        protected $table = 'members';

        protected $primaryKey = 'region';

        protected $keyType = 'string';
    };
    $class = $column === 'code' ? $byCode::class : $byRegion::class;
    Member::resolveRelationUsing('referralsByColumn', fn (Member $member) => $member->hasMany($class, 'referrer_id'));
}

describe('what moves', function () {
    it('changes nothing on a moved row but its link and updated_at', function (bool $rowByRow, bool $partly) {
        $this->travelTo('2026-01-01 10:00:00');
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: $rowByRow));
        $orders = $other->orders()->createMany([['status' => 'open'], ['status' => 'old', 'archived' => true], ['status' => 'paid']]);
        $orders[1]->delete();
        $before = DB::table('orders')->get()->keyBy('id')->map(fn (stdClass $row): array => (array) $row)->all();
        $this->travelTo('2026-02-02 10:00:00');
        $merge = Reconcile::merge($keep, $other);
        ($partly ? $merge->pick("orders[{$orders[2]->id}]", Choice::Leave) : $merge)->apply();

        foreach (DB::table('orders')->get() as $row) {
            $stays = $partly && $row->id === $orders[2]->id;
            expect((array) $row)->toBe($stays ? $before[$row->id] : [...$before[$row->id], 'customer_id' => $keep->id, 'updated_at' => '2026-02-02 10:00:00']);
        }
    })->with(['in bulk' => [false], 'row by row' => [true]])->with(['all' => [false], 'some' => [true]]);

    it('touches a pivot row only when the relation keeps its timestamps', function (string $relation, array $touched, bool $rowByRow, bool $partly) {
        Schema::table('customer_tag', function (Blueprint $table) {
            foreach (['created_at', 'updated_at', 'linked_at', 'relinked_at'] as $column) {
                $table->timestamp($column)->default('2026-01-01 10:00:00');
            }
        });
        Customer::resolveRelationUsing('createdTags', fn (Customer $customer) => $customer->belongsToMany(Tag::class)->withTimestamps(updatedAt: false));
        if ($relation === 'createdTags' && in_array(false, (new Customer)->createdTags()->getPivotColumns(), true)) {
            $this->markTestSkipped('This Laravel takes false for the name of the column.');
        }
        Customer::resolveRelationUsing('updatedTags', fn (Customer $customer) => $customer->belongsToMany(Tag::class)->withPivot('updated_at'));
        $this->travelTo('2026-02-02 10:00:00');
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation($relation, rowByRow: $rowByRow));
        [$one, $two] = [Tag::create(['name' => 'x']), Tag::create(['name' => 'y'])];
        $other->tags()->attach([$one->id => ['role' => 'owner'], $two->id => ['role' => 'payer']]);
        $before = DB::table('customer_tag')->orderBy('tag_id')->get()->map(fn (stdClass $row): array => (array) $row)->all();
        $merge = Reconcile::merge($keep, $other);
        ($partly ? $merge->pick("{$relation}[{$two->id}]", Choice::Leave) : $merge)->apply();
        $moved = ['customer_id' => $keep->id, ...array_fill_keys($touched, '2026-02-02 10:00:00')];
        expect(DB::table('customer_tag')->orderBy('tag_id')->get()->map(fn (stdClass $row): array => (array) $row)->all())
            ->toBe([[...$before[0], ...$moved], $partly ? $before[1] : [...$before[1], ...$moved]]);
    })->with([
        'no timestamps' => ['tags', []],
        'a custom pivot without timestamps' => ['castTags', []],
        'timestamps' => ['stampedTags', ['updated_at']],
        'timestamps of another name' => ['customStampedTags', ['relinked_at']],
        'only created_at' => ['createdTags', []],
        'updated_at as any other column' => ['updatedTags', []],
    ])->with(['in bulk' => [false], 'row by row' => [true]])->with(['all' => [false], 'some' => [true]]);

    it('moves every kind of relation row by row as well, with the events of its model', function (string $relation, Closure $give, string $model) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation($relation, rowByRow: true));
        $give($other);
        $saved = [];
        $model::saved(function (Model $row) use (&$saved) {
            $saved[] = $row::class;
        });
        $result = Reconcile::merge($keep, $other)->apply();
        expect($saved)->toBe([$model])->and($result->moved[$relation])->toHaveCount(1)
            ->and($keep->{$relation}()->count())->toBe(1)->and($other->{$relation}()->count())->toBe(0);
    })->with([
        'has-many' => ['orders', fn (Customer $c) => $c->orders()->create(['status' => 'open']), Order::class],
        'has-one' => ['profile', fn (Customer $c) => $c->profile()->create(['bio' => 'x']), Profile::class],
        'morph-many' => ['comments', fn (Customer $c) => $c->comments()->create(['body' => 'hi']), Comment::class],
        'belongs-to-many' => ['castTags', fn (Customer $c) => $c->tags()->attach(Tag::create(['name' => 'x'])), CastTag::class],
        'morph-to-many' => ['labels', fn (Customer $c) => $c->labels()->attach(Label::create(['name' => 'x'])), MorphPivot::class],
    ]);

    it('leaves rows of another morph type alone that hold the same key', function (bool $rowByRow, bool $partly) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('comments', rowByRow: $rowByRow)->relation('labels', rowByRow: $rowByRow));
        [$one, $two] = [Label::create(['name' => 'x']), Label::create(['name' => 'y'])];
        $other->labels()->attach([$one->id, $two->id]);
        $comments = $other->comments()->createMany([['body' => 'hi'], ['body' => 'ho']]);
        DB::table('labelables')->insert(['label_id' => $one->id, 'labelable_type' => Vendor::class, 'labelable_id' => $other->id]);
        DB::table('comments')->insert(['commentable_type' => Vendor::class, 'commentable_id' => $other->id, 'body' => 'of a vendor']);
        $merge = Reconcile::merge($keep, $other);
        ($partly ? $merge->pick("labels[{$two->id}]", Choice::Leave)->pick("comments[{$comments[1]->id}]", Choice::Leave) : $merge)->apply();
        expect(DB::table('labelables')->where('labelable_type', Vendor::class)->pluck('labelable_id')->all())->toBe([$other->id])
            ->and(DB::table('comments')->where('commentable_type', Vendor::class)->pluck('commentable_id')->all())->toBe([$other->id])
            ->and([$keep->labels()->count(), $keep->comments()->count()])->toBe($partly ? [1, 1] : [2, 2])
            ->and([$other->labels()->count(), $other->comments()->count()])->toBe($partly ? [1, 1] : [0, 0]);
    })->with(['in bulk' => [false], 'row by row' => [true]])->with(['all' => [false], 'some' => [true]]);

    it('moves in lists of 500 when a row stays', function () {
        [$keep, $other] = storedCustomers();
        Order::insert(array_fill(0, 1002, ['customer_id' => $other->id, 'status' => 'open']));
        $stays = Order::query()->max('id');
        DB::enableQueryLog();
        $result = Reconcile::merge($keep, $other)->pick("orders[{$stays}]", Choice::Leave)->apply();
        expect(Order::query()->where('customer_id', $keep->id)->count())->toBe(1001)
            ->and(Order::query()->where('customer_id', $other->id)->pluck('id')->all())->toBe([$stays])
            ->and($result->moved['orders'])->toHaveCount(1001)
            ->and(collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'update "orders"'))->count())->toBe(3);
    });

    it('moves the rows of two relations over one table, each by its own column', function (bool $rowByRow) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('homeGames', rowByRow: $rowByRow)->relation('awayGames', rowByRow: $rowByRow));
        $third = Member::create(['name' => 'c']);
        $game = fn (Member $home, Member $away): Game => Game::create(['home_id' => $home->id, 'away_id' => $away->id, 'played_on' => '2026-01-01']);
        [$both, $home, $away] = [$game($other, $other), $game($other, $third), $game($third, $other)];
        $result = Reconcile::merge($keep, $other)->apply();
        expect(Game::query()->orderBy('id')->get(['home_id', 'away_id'])->map(fn (Game $game): array => [$game->home_id, $game->away_id])->all())
            ->toBe([[$keep->id, $keep->id], [$keep->id, $third->id], [$third->id, $keep->id]])
            ->and($result->moved)->toBe(['homeGames' => [(string) $both->id, (string) $home->id], 'awayGames' => [(string) $both->id, (string) $away->id]]);
    })->with(['in bulk' => [false], 'row by row' => [true]]);

    it('moves the rows of two relations over the same link once, and lists them under both', function (bool $first, bool $second, int $saves) {
        Customer::resolveRelationUsing('allOrders', fn (Customer $customer) => $customer->hasMany(Order::class));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: $first)->relation('allOrders', rowByRow: $second)->relation('tags')->relation('castTags'));
        [$one, $two] = $other->orders()->createMany([['status' => 'a'], ['status' => 'b']])->all();
        $other->tags()->attach($tag = Tag::create(['name' => 'x']));
        $count = 0;
        Order::saved(function () use (&$count) {
            $count++;
        });
        $result = Reconcile::merge($keep, $other)->pick("orders[{$two->id}]", Choice::Leave)->pick("allOrders[{$two->id}]", Choice::Leave)->apply();
        expect($result->moved)->toBe(['orders' => [(string) $one->id], 'allOrders' => [(string) $one->id], 'tags' => [(string) $tag->id], 'castTags' => [(string) $tag->id]])
            ->and($keep->orders()->pluck('id')->all())->toBe([$one->id])->and($other->orders()->pluck('id')->all())->toBe([$two->id])
            ->and($keep->tags()->count())->toBe(1)->and($count)->toBe($saves);
    })->with(['in bulk' => [false, false, 0], 'the first row by row' => [true, false, 1], 'the second row by row' => [false, true, 1]]);

    it('moves rows of the own table, the retired record included', function (bool $rowByRow) {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->relation('referrals', rowByRow: $rowByRow));
        $third = Member::create(['name' => 'c', 'referrer_id' => $other->id]);
        $other->update(['referrer_id' => $other->id]);
        Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep)->apply();
        expect([$keep->fresh()->referrer_id, $other->fresh()->referrer_id, $third->fresh()->referrer_id])->toBe([null, $keep->id, $keep->id])
            ->and($other->fresh()->merged_into_id)->toBe($keep->id);
    })->with(['in bulk' => [false], 'row by row' => [true]]);

    it('moves a row whose link is its primary key', function (bool $rowByRow) {
        Schema::create('passports', function (Blueprint $table) {
            $table->foreignId('customer_id')->primary()->constrained();
            $table->string('number');
        });
        $passport = new class extends Model
        {
            public $timestamps = false;

            public $incrementing = false;

            protected $table = 'passports';

            protected $primaryKey = 'customer_id';
        };
        Customer::resolveRelationUsing('passport', fn (Customer $customer) => $customer->hasOne($passport::class, 'customer_id'));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('passport', rowByRow: $rowByRow));
        DB::table('passports')->insert(['customer_id' => $other->id, 'number' => 'X1']);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(DB::table('passports')->get()->map(fn (stdClass $row): array => (array) $row)->all())->toBe([['customer_id' => $keep->id, 'number' => 'X1']])
            ->and($result->moved)->toBe(['passport' => [(string) $other->id]]);
    })->with(['in bulk' => [false], 'row by row' => [true]]);

    it('moves the key as it is stored, whatever the row makes of it', function () {
        $order = new class extends Order
        {
            protected $table = 'orders';

            protected function customerId(): Attribute
            {
                return Attribute::make(get: fn (int $id): string => "C-{$id}", set: fn (): never => throw new LogicException('set'));
            }
        };
        Customer::resolveRelationUsing('codedOrders', fn (Customer $customer) => $customer->hasMany($order::class, 'customer_id'));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('codedOrders', rowByRow: true));
        DB::table('orders')->insert(['customer_id' => $other->id, 'status' => 'open']);
        Reconcile::merge($keep, $other)->apply();
        expect(DB::table('orders')->pluck('customer_id')->all())->toBe([$keep->id]);
    });

    it('merges on a connection with a table prefix', function () {
        [$keep, $other] = prefixedVendors(fn (Reconciliation $r) => $r->relation('contacts')->retire(Retire::Delete)->ignoreLink('"vendor_files"', 'vendor_id'));
        DB::connection('prefixed')->table('vendor_contacts')->insert(['vendor_id' => $other->id, 'name' => 'c']);
        Reconcile::merge($keep, $other)->apply();
        expect(DB::connection('prefixed')->table('vendor_contacts')->pluck('vendor_id')->all())->toBe([$keep->id])
            ->and(DB::connection('prefixed')->table('vendors')->pluck('id')->all())->toBe([$keep->id]);
    });
});

describe('two types of rows in one pivot', function () {
    it('moves both', function (bool $rowByRow, Retire $retire) {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts', rowByRow: $rowByRow)->relation('videos', rowByRow: $rowByRow), $retire);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(topicables($keep))->toBe(['Post 1', 'Video 1', 'Video 2'])->and(topicables($other))->toBe([])
            ->and($result->moved)->toBe(['posts' => ['1'], 'videos' => ['1', '2']]);
    })->with(['in bulk' => [false], 'row by row' => [true]])->with(['marking' => [Retire::Mark], 'deleting, with a cascade' => [Retire::Delete]]);

    it('deletes the shared rows of both, also when they have the same id', function () {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts', shared: Shared::Delete)->relation('videos', shared: Shared::Delete));
        $keep->posts()->attach(1);
        $keep->videos()->attach(1);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(topicables($keep))->toBe(['Post 1', 'Video 1', 'Video 2'])->and(topicables($other))->toBe([])
            ->and($result->deleted)->toBe(['posts' => ['1'], 'videos' => ['1']])->and($result->moved)->toBe(['posts' => [], 'videos' => ['2']]);
    });

    it('follows a pick for one, whatever the pick is for the other with the same id', function (string $stays, array $kept, array $left) {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->relation('videos'));
        Reconcile::merge($keep, $other)->pick($stays, Choice::Leave)->apply();
        expect(topicables($keep))->toBe($kept)->and(topicables($other))->toBe($left);
    })->with([
        'the post stays' => ['posts[1]', ['Video 1', 'Video 2'], ['Post 1']],
        'the video stays' => ['videos[1]', ['Post 1', 'Video 2'], ['Video 1']],
    ]);

    it('leaves the type alone that has no relation and is ignored', function () {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts')->ignoreLink('topicables', 'topic_id'));
        $result = Reconcile::merge($keep, $other)->apply();
        expect(topicables($keep))->toBe(['Post 1'])->and(topicables($other))->toBe(['Video 1', 'Video 2'])->and($result->moved)->toBe(['posts' => ['1']]);
    });

    it('deletes no row of a type that has no relation', function () {
        [$keep, $other] = twoTopics(fn (Reconciliation $r) => $r->relation('posts'), Retire::Delete);
        expectNothingWritten(Reconcile::merge($keep, $other), MergeBlocked::class, 'topicables');
    });
});

describe('paired rows', function () {
    it('lists them by their primary key, not by what they pair on', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', pairOn: ['line_1', 'city']));
        $keep->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'x'], ['line_1' => 'Main 2', 'city' => 'x']]);
        $rows = $other->addresses()->createMany([['line_1' => 'Main 1', 'city' => 'x'], ['line_1' => 'Main 2', 'city' => 'x'], ['line_1' => 'Main 3', 'city' => 'x']]);
        $result = Reconcile::merge($keep, $other)->pick('addresses[Main 2,x]', Choice::Delete)->apply();
        expect($result->moved)->toBe(['orders' => [], 'addresses' => [(string) $rows[2]->id]])
            ->and($result->leftBehind)->toBe(['orders' => [], 'addresses' => [['key' => (string) $rows[0]->id, 'reason' => 'paired']]])
            ->and($result->deleted)->toBe(['orders' => [], 'addresses' => [(string) $rows[1]->id]])
            ->and($other->addresses()->pluck('id')->all())->toBe([$rows[0]->id])->and($keep->addresses()->count())->toBe(3);
    });

    it('soft-deletes one when its model does, and leaves one that already is as it was', function () {
        $this->travelTo('2026-02-02 10:00:00');
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', pairOn: ['status'], shared: Shared::Delete));
        $keep->orders()->createMany([['status' => 'open'], ['status' => 'paid', 'deleted_at' => '2026-01-01 00:00:00']]);
        [$open, $paid] = $other->orders()->createMany([['status' => 'open', 'archived' => true], ['status' => 'paid', 'deleted_at' => '2026-01-01 00:00:00']])->all();
        $deleted = [];
        Order::deleted(function (Order $order) use (&$deleted) {
            $deleted[] = $order->id;
        });
        $result = Reconcile::merge($keep, $other)->apply();
        expect($result->deleted)->toBe(['orders' => [(string) $open->id, (string) $paid->id]])->and($deleted)->toBe([$open->id])
            ->and(DB::table('orders')->where('customer_id', $other->id)->orderBy('id')->pluck('deleted_at')->all())->toBe(['2026-02-02 10:00:00', '2026-01-01 00:00:00']);
    });

    it('deletes a pivot row of its own morph type only', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('labels', shared: Shared::Delete));
        $label = Label::create(['name' => 'x']);
        $keep->labels()->attach($label);
        $other->labels()->attach($label);
        DB::table('labelables')->insert(['label_id' => $label->id, 'labelable_type' => Vendor::class, 'labelable_id' => $other->id]);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(DB::table('labelables')->where('labelable_id', $other->id)->pluck('labelable_type')->all())->toBe([Vendor::class])
            ->and($result->deleted)->toBe(['labels' => [(string) $label->id]]);
    });

    it('deletes a row once that two relations hold', function (Closure $relate) {
        Customer::resolveRelationUsing('allAddresses', fn (Customer $customer) => $customer->hasMany(Address::class));
        Schema::table('addresses', fn (Blueprint $table) => $table->foreignId('billed_id')->nullable()->constrained('customers'));
        Customer::resolveRelationUsing('billed', fn (Customer $customer) => $customer->hasMany(Address::class, 'billed_id'));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $relate($r->ignoreLink('addresses', 'billed_id')));
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x', 'billed_id' => $keep->id]);
        $row = $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x', 'billed_id' => $other->id]);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(Address::query()->find($row->id))->toBeNull()->and(array_values($result->deleted))->toBe([[(string) $row->id], [(string) $row->id]]);
    })->with([
        'over the same link' => [fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('allAddresses', ['city'], Shared::Delete)],
        'over two columns' => [fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('billed', ['line_1'], Shared::Delete)],
    ]);
});

describe('the fields', function () {
    it('copies what is stored, without reading it through a cast, accessor or mutator', function () {
        [$keep, $other] = storedCustomers(null, ['name' => 'a'], ['name' => 'b', 'private_note' => 'secret', 'nickname' => 'shout', 'vip' => true]);
        DB::table('customers')->where('id', $other->id)->update(['settings' => '{"b": 1,   "a": 2}', 'phone' => ' 06 ']);
        $stored = (array) DB::table('customers')->find($other->id);
        $result = Reconcile::merge($keep, $other)->pick('name', Choice::Take)->pick('vip', Choice::Take)->apply();
        $taken = ['name', 'nickname', 'phone', 'vip', 'settings', 'private_note'];
        expect(array_intersect_key((array) DB::table('customers')->find($keep->id), array_flip($taken)))->toBe(array_intersect_key($stored, array_flip($taken)))
            ->and($keep->fresh()->private_note)->toBe('secret')->and($keep->fresh()->settings)->toBe(['b' => 1, 'a' => 2])
            ->and(array_keys($result->fieldsWritten))->toBe($taken)
            ->and($result->fieldsWritten['name'])->toBe(['from' => 'a', 'to' => 'b'])
            ->and($result->fieldsWritten['private_note'])->toBe(['from' => null, 'to' => $stored['private_note']]);
    });

    it('writes a value that the model itself takes for the same', function () {
        $keep = TimedCustomer::create(['name' => 'a']);
        $other = TimedCustomer::create(['name' => 'a']);
        DB::table('customers')->where('id', $keep->id)->update(['born_on' => '2026-01-01 10:00:00.111111']);
        DB::table('customers')->where('id', $other->id)->update(['born_on' => '2026-01-01 10:00:00.222222']);
        Customer::$configure = null;
        $result = Reconcile::merge($keep, $other)->pick('born_on', Choice::Take)->apply();
        expect(DB::table('customers')->where('id', $keep->id)->value('born_on'))->toBe('2026-01-01 10:00:00.222222')
            ->and($result->fieldsWritten)->toBe(['born_on' => ['from' => '2026-01-01 10:00:00.111111', 'to' => '2026-01-01 10:00:00.222222']]);
    });

    it('writes a double with every digit it has', function (string $class, float $score, float $keepScore) {
        Schema::table('customers', fn (Blueprint $table) => $table->double('score')->nullable());
        $precision = ini_set('precision', '14');
        Customer::$configure = null;
        [$keep, $other] = [$class::create(['name' => 'a']), $class::create(['name' => 'a'])];
        // As text, because a float in a binding is what loses them.
        DB::statement("update customers set score = case id when {$keep->id} then ".var_export($keepScore, true).' else '.var_export($score, true).' end');

        try {
            $result = Reconcile::merge($keep, $other)->pick('score', Choice::Take)->apply();
            expect(DB::table('customers')->where('id', $keep->id)->value('score'))->toBe($score)->and($result->fieldsWritten['score'])->toBe(['from' => $keepScore, 'to' => $score]);
        } finally {
            ini_set('precision', (string) $precision);
        }
    })->with([
        'without a cast' => [Customer::class, 0.1234567890123456, 1.5],
        'with a cast' => [ScoredCustomer::class, 0.1234567890123456, 1.5],
        'that the cast takes for the one it replaces' => [ScoredCustomer::class, 1.2345678901234567e-16, 2.5e-16],
        'very large' => [Customer::class, 1.2345678901234567e+30, 1.5],
    ]);

    it('moves a unique double', function () {
        Schema::table('customers', fn (Blueprint $table) => $table->double('score')->nullable()->unique());
        [$keep, $other] = storedCustomers(fn () => null);
        DB::statement("update customers set score = 0.1234567890123456 where id = {$other->id}");
        $result = Reconcile::merge($keep, $other)->apply();
        expect($result->uniqueValuesMoved)->toBe(['score' => 0.1234567890123456])
            ->and(DB::table('customers')->orderBy('id')->pluck('score')->all())->toBe([0.1234567890123456, null]);
    });

    it('finds a unique double that another record holds', function () {
        Schema::table('customers', function (Blueprint $table) {
            $table->double('score')->nullable();
            $table->unique(['score', 'name']);
        });
        [$keep, $other] = storedCustomers(fn () => null);
        DB::statement("update customers set score = 0.1234567890123456 where id = {$other->id}");
        DB::statement("insert into customers (name, score) values ('a', 0.1234567890123456)");
        expectNothingWritten(Reconcile::merge($keep, $other), MergeBlocked::class, 'the same values as');
    });

    it('takes an empty value when that is picked', function () {
        [$keep, $other] = storedCustomers(null, ['phone' => '06']);
        $result = Reconcile::merge($keep, $other)->pick('phone', Choice::Take)->apply();
        expect($keep->fresh()->phone)->toBeNull()->and($result->fieldsWritten)->toBe(['phone' => ['from' => '06', 'to' => null]]);
    });

    it('tells what is stored when an event of the model changed it', function () {
        [$keep, $other] = storedCustomers(null, [], ['phone' => '06 12']);
        Customer::saving(fn (Customer $customer) => $customer->phone = str_replace(' ', '', (string) $customer->phone));
        $result = Reconcile::merge($keep, $other)->apply();
        expect($keep->fresh()->phone)->toBe('0612')->and($result->fieldsWritten)->toBe(['phone' => ['from' => null, 'to' => '0612']]);
    });

    it('does not save the kept record without a picked field', function () {
        $this->travelTo('2026-01-01 10:00:00');
        [$keep, $other] = storedCustomers();
        $before = (array) DB::table('customers')->find($keep->id);
        $this->travelTo('2026-02-02 10:00:00');
        $saved = 0;
        Customer::saving(function () use (&$saved) {
            $saved++;
        });
        $result = Reconcile::merge($keep, $other)->apply();
        expect($saved)->toBe(0)->and((array) DB::table('customers')->find($keep->id))->toBe($before)->and($result->fieldsWritten)->toBe([]);
    });

    it('moves a unique value over the one the kept record has, and one of several columns', function () {
        [$keep, $other] = twoVendors(['slug' => 'kept', 'email' => null, 'region' => 'north'], ['slug' => 'acme', 'email' => 'a@x.nl', 'region' => 'north']);
        $result = Reconcile::merge($keep, $other)->apply();
        expect($result->uniqueValuesMoved)->toBe(['email' => 'a@x.nl'])
            ->and($keep->fresh()->email)->toBe('a@x.nl')->and($other->fresh()->email)->toBeNull();

        [$keep, $other] = twoMembers(keep: ['code' => 'OLD'], other: ['code' => 'NEW']);
        $result = Reconcile::merge($keep, $other)->pick('code', Choice::Take)->apply();
        expect($result->uniqueValuesMoved)->toBe(['code' => 'NEW'])->and($result->fieldsWritten)->toBe(['code' => ['from' => 'OLD', 'to' => 'NEW']])
            ->and($keep->fresh()->code)->toBe('NEW')->and($other->fresh()->code)->toBeNull();
    });

    it('writes the own link of the kept record before the rows move', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referrals'));
        $third = Member::create(['name' => 'c']);
        $keep->update(['referrer_id' => $other->id]);
        $other->update(['referrer_id' => $third->id]);
        Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Take)->pick("referrals[{$keep->id}]", Choice::Leave)->apply();
        expect($keep->fresh()->referrer_id)->toBe($third->id)->and($other->fresh())->toBeNull();
    });
});

describe('a merge that stops', function () {
    it('refuses a plan that was applied before', function (Closure $make, string $message) {
        [$keep, $other] = $make();
        $merge = Reconcile::merge($keep, $other);
        $merge->apply();
        expectNothingWritten($merge, CannotMerge::class, $keep::class." {$keep->getKey()}", $message);
    })->with([
        'soft-deleted' => [fn () => storedCustomers(), 'the other record is already retired'],
        'marked' => [fn () => twoMembers(), 'the other record is already retired'],
        'deleted' => [fn () => twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)), 'the other record is not in the database'],
    ]);

    it('refuses the opposite merge once one of the two is done', function () {
        [$keep, $other] = storedCustomers();
        $opposite = Reconcile::merge($other, $keep);
        Reconcile::merge($keep, $other)->apply();
        expectNothingWritten($opposite, CannotMerge::class, 'the kept record is already retired');
    });

    it('refuses a record that is gone', function () {
        [$keep, $other] = storedCustomers();
        $merge = Reconcile::merge($keep, $other);
        DB::table('customers')->delete($keep->id);
        expectNothingWritten($merge, CannotMerge::class, 'the kept record is not in the database');
    });

    it('says the plan is stale before it says what blocks it', function () {
        [$keep, $other] = storedCustomers();
        $merge = Reconcile::merge($keep, $other);
        Invoice::create(['customer_id' => $other->id]);
        $other->update(['phone' => '06']);
        expectNothingWritten($merge, StaleMerge::class);
    });

    it('names every conflict, and no value that is stored', function () {
        Schema::table('orders', fn (Blueprint $table) => $table->unique(['customer_id', 'archived']));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', pairOn: ['status']), ['phone' => '06-private']);
        $keep->orders()->create(['status' => 'kept-private']);
        $order = $other->orders()->create(['status' => 'other-private']);
        Invoice::create(['customer_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other);
        expectNothingWritten($merge, MergeBlocked::class, Customer::class." {$other->id}", 'invoices', 'customer_id', 'orders_customer_id_archived_unique', "row {$order->id} of orders");
        expect(fn () => $merge->apply())->toThrow(fn (MergeBlocked $e) => expect($e->getMessage())->not->toContain('private'));
    });

    it('stops when an event of a model cancels a write', function (Closure $make, Closure $cancel, string $class, string $what) {
        [$keep, $other] = $make();
        $cancel();
        $key = DB::table((new $class)->getTable())->where($class === Customer::class && $what === 'save' ? ['id' => $keep->id] : [])->max('id');
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, $keep::class." {$keep->id}", "{$class} {$key}", $what);
    })->with([
        'saving the kept record' => [fn () => storedCustomers(other: ['phone' => '06']), fn () => Customer::saving(fn () => false), Customer::class, 'save'],
        'updating the kept record' => [fn () => storedCustomers(other: ['phone' => '06']), fn () => Customer::updating(fn () => false), Customer::class, 'save'],
        'saving a row' => [fn () => tap(storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true)), fn (array $two) => $two[1]->orders()->create(['status' => 'x'])), fn () => Order::saving(fn () => false), Order::class, 'save'],
        'updating a row' => [fn () => tap(storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true)), fn (array $two) => $two[1]->orders()->create(['status' => 'x'])), fn () => Order::updating(fn () => false), Order::class, 'save'],
        'deleting a paired row' => [fn () => tap(storedCustomers(fn (Reconciliation $r) => $r->relation('profile', shared: Shared::Delete)), fn (array $two) => array_map(fn (Customer $c) => $c->profile()->create(['bio' => 'x']), $two)), fn () => Profile::deleting(fn () => false), Profile::class, 'delete'],
        'soft-deleting the other record' => [fn () => storedCustomers(), fn () => Customer::deleting(fn () => false), Customer::class, 'delete'],
        'deleting the other record' => [fn () => storedCustomers(fn (Reconciliation $r) => $r->retire(Retire::Delete)), fn () => Customer::deleting(fn () => false), Customer::class, 'delete'],
        'force-deleting the other record' => [fn () => storedCustomers(fn (Reconciliation $r) => $r->retire(Retire::Delete)), fn () => Customer::forceDeleting(fn () => false), Customer::class, 'delete'],
    ]);

    it('stops when a row that moved is not on the kept record any more', function (string $relation, Closure $give, bool $rowByRow, Closure $take) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('profile', shared: Shared::Delete)->relation($relation, rowByRow: $rowByRow));
        array_map(fn (Customer $customer) => $customer->profile()->create(['bio' => 'x']), [$keep, $other]);
        $give($other);
        $third = Customer::create(['name' => 'c']);
        // After the move, and before the kept record is reported to have the row.
        Profile::deleted(fn () => $take(DB::table((new Customer)->{$relation}() instanceof BelongsToMany ? 'customer_tag' : $relation), $third));
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, Customer::class." {$other->id}", Customer::class." {$keep->id}", "the relation {$relation}", 'moved');
    })->with([
        'has-many' => ['orders', fn (Customer $c) => $c->orders()->createMany([['status' => 'a'], ['status' => 'b']])],
        'morph-many' => ['comments', fn (Customer $c) => $c->comments()->createMany([['body' => 'a'], ['body' => 'b']])],
        'belongs-to-many' => ['tags', fn (Customer $c) => $c->tags()->attach([Tag::create(['name' => 'a'])->id, Tag::create(['name' => 'b'])->id])],
    ])->with(['in bulk' => [false], 'row by row' => [true]])->with([
        'one is deleted' => [fn (Builder $rows) => $rows->limit(1)->delete()],
        'all are deleted' => [fn (Builder $rows) => $rows->delete()],
        'they go to a third record' => [fn (Builder $rows, Customer $third) => $rows->update([collect(['customer_id', 'commentable_id'])->first(fn (string $column) => Schema::hasColumn($rows->from, $column)) => $third->id])],
    ]);

    it('stops when the events of one relation take away what another one moved', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true)->relation('comments', rowByRow: true));
        $other->orders()->create(['status' => 'a']);
        $other->comments()->create(['body' => 'x']);
        Comment::saved(fn () => DB::table('orders')->delete());
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, 'the relation orders');
    });

    it('stops when deleting the other record takes along a row that moved', function (string $class, bool $hasStringKeys, string $onDelete) {
        $table = (new $class)->getTable();
        $key = fn (Blueprint $blueprint, string $name) => $hasStringKeys ? $blueprint->string($name) : $blueprint->unsignedBigInteger($name);
        Schema::table($table, fn (Blueprint $blueprint) => $key($blueprint, 'partner')->nullable()->unique());
        Schema::create('parcels', function (Blueprint $blueprint) use ($key, $table, $onDelete) {
            $key($blueprint, 'code')->primary();
            $key($blueprint, 'owner')->nullable();
            $blueprint->foreign('owner')->references('partner')->on($table)->onDelete($onDelete);
        });
        $class::resolveRelationUsing('owned', fn (Model $record) => $record->hasMany(Parcel::class, 'owner'));
        $class::$configure = fn (Reconciliation $r) => $r->relation('owned')->ignore('partner')->retire(Retire::Delete);
        [$keep, $other, $third] = array_map(fn (string $name): Model => $class::create(['name' => $name]), ['a', 'b', 'c']);
        // The row points at the third record now, and at the other one once it has moved.
        DB::table($table)->where($keep->getKeyName(), $other->getKey())->update(['partner' => $keep->getKey()]);
        DB::table($table)->where($keep->getKeyName(), $third->getKey())->update(['partner' => $other->getKey()]);
        DB::table('parcels')->insert(['code' => $hasStringKeys ? '100A' : 100, 'owner' => $other->getKey()]);
        $merge = Reconcile::merge($keep->fresh(), $other->fresh());
        expect(conflictsIn($merge->preview()))->toBe([]);
        expectNothingWritten($merge, CannotMerge::class, "{$class} {$other->getKey()}", "{$class} {$keep->getKey()}", 'the relation owned', 'moved', 'a foreign key');
    })->with(['integer keys' => [Customer::class, false], 'string keys' => [Account::class, true]])->with(['cascade', 'set null']);

    it('stops when retiring the other record in another way takes along a row that moved', function (Closure $make, string $relation) {
        expectNothingWritten(Reconcile::merge(...$make()), CannotMerge::class, "the relation {$relation}", 'moved');
    })->with([
        'a listener of the soft delete' => [function () {
            Customer::deleted(fn () => DB::table('orders')->delete());

            return tap(storedCustomers(), fn (array $two) => $two[1]->orders()->create(['status' => 'a']));
        }, 'orders'],
        'a trigger on the mark column' => [function () {
            DB::unprepared('create trigger lose_contacts after update of merged_into_id on vendors begin delete from vendor_contacts; end');

            return tap(
                twoVendors([], [], fn (Reconciliation $r) => $r->relation('contacts')->retire(Retire::Mark, 'merged_into_id')),
                fn (array $two) => $two[1]->contacts()->create(['name' => 'Jan']),
            );
        }, 'contacts'],
    ]);

    it('lets the other record go when it is a related row of its own', function () {
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referrals'));
        $other->update(['referrer_id' => $other->id]);
        $third = Member::create(['name' => 'c', 'referrer_id' => $other->id]);
        $result = Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep)->apply();
        expect($result->moved['referrals'])->toBe([(string) $other->id, (string) $third->id])
            ->and(Member::pluck('referrer_id', 'id')->all())->toBe([$keep->id => null, $third->id => $keep->id]);
    });

    it('stops when a relation goes by a morph key without its type, next to the one with it', function (array $names) {
        Customer::resolveRelationUsing('untypedComments', fn (Customer $customer) => $customer->hasMany(Comment::class, 'commentable_id'));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation($names[0])->relation($names[1]));
        $other->comments()->create(['body' => 'hi']);
        Comment::create(['commentable_type' => Vendor::class, 'commentable_id' => $other->id, 'body' => 'of a vendor']);
        expectNothingWritten(Reconcile::merge($keep, $other), StaleMerge::class);
    })->with(['after it' => [['comments', 'untypedComments']], 'before it' => [['untypedComments', 'comments']]]);

    it('does not delete a row that another relation moves', function () {
        Schema::table('addresses', fn (Blueprint $table) => $table->foreignId('billed_id')->nullable()->constrained('customers'));
        Customer::resolveRelationUsing('billed', fn (Customer $customer) => $customer->hasMany(Address::class, 'billed_id'));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('addresses', ['line_1'], Shared::Delete)->relation('billed'));
        $keep->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        $other->addresses()->create(['line_1' => 'Main 1', 'city' => 'x', 'billed_id' => $other->id]);
        expectNothingWritten(Reconcile::merge($keep, $other), MergeBlocked::class, 'addresses and billed');
    });

    it('leaves nothing behind, whichever statement fails', function (bool $rowByRow) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: $rowByRow)->relation('tags', shared: Shared::Delete, rowByRow: $rowByRow)
            ->relation('addresses', ['line_1'], Shared::Delete, $rowByRow), other: ['phone' => '06', 'email' => 'a@x.nl']);
        $tag = Tag::create(['name' => 'x']);
        foreach ([$keep, $other] as $customer) {
            $customer->tags()->attach($tag);
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        }
        $other->tags()->attach(Tag::create(['name' => 'y']));
        $other->orders()->create(['status' => 'open']);
        $merge = Reconcile::merge($keep, $other);
        $before = everyRow();
        [$statement, $failing, $result] = [0, 0, null];
        DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$statement, &$failing) {
            if ($connection->transactionLevel() > 0 && ++$statement === $failing) {
                throw new RuntimeException('boom');
            }
        });

        while ($result === null) {
            [$statement, $failing] = [0, $failing + 1];

            try {
                $result = $merge->apply();
            } catch (RuntimeException $e) {
                expect($e->getMessage())->toBe('boom')->and(everyRow())->toBe($before)->and(DB::transactionLevel())->toBe(0);
            }
        }

        expect($failing)->toBeGreaterThan(20)->and($result->moved['orders'])->toHaveCount(1)->and($other->fresh()->trashed())->toBeTrue();
    })->with(['in bulk' => [false], 'row by row' => [true]]);

    it('stops when an event of a row undoes its move', function (Closure $undo) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true));
        $other->orders()->create(['status' => 'open']);
        $undo($other);
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, Customer::class." {$keep->id}", 'orders');
    })->with([
        'before it is saved' => [fn (Customer $other) => Order::saving(fn (Order $order) => $order->customer_id = $other->id)],
        'after it is saved' => [fn (Customer $other) => Order::saved(fn (Order $order) => DB::table('orders')->where('id', $order->id)->update(['customer_id' => $other->id]))],
        'by deleting it' => [fn () => Order::saved(fn (Order $order) => $order->newModelQuery()->whereKey($order->id)->toBase()->delete())],
    ]);
});

describe('a row that two links hold', function () {
    it('is never lost by the pick for one of them', function (bool $keepHolds, bool $isPivot, bool $hasStringKeys, bool $turned) {
        $add = twoLinks($isPivot, $hasStringKeys);
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => nameLinks($r, ['owned', 'given'], $isPivot, $turned), other: ['phone' => '06']);
        $add($keep->id, null, 2);
        $add($other->id, $keepHolds ? $keep->id : $other->id, 1);
        $merge = Reconcile::merge($keep, $other)->pick(linkPath('owned', $isPivot, $hasStringKeys), Choice::Delete);
        expectNothingWritten($merge, MergeBlocked::class, 'Pick leave');
    })->with(['the other record by both' => [false], 'the kept record by the second' => [true]])->with('rows and keys')->with('naming order');

    it('moves by both', function (bool $isPivot, bool $hasStringKeys, bool $turned) {
        $add = twoLinks($isPivot, $hasStringKeys);
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => nameLinks($r, ['owned', 'given'], $isPivot, $turned));
        $add($other->id, $other->id, 1);
        Reconcile::merge($keep, $other)->apply();
        $row = DB::table($isPivot ? 'customer_parcel' : 'parcels')->sole();
        expect([$row->owner_id, $row->giver_id])->toBe([$keep->id, $keep->id]);
    })->with('rows and keys')->with('naming order');
});

describe('related rows that change between the check and the move', function () {
    it('notices a new row', function (string $relation, ?array $pairOn, string $first, Closure $add, bool $isShared, ?Choice $pick, Shared $shared, bool $rowByRow) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation($relation, $pairOn, $shared, $rowByRow), other: ['phone' => '06']);
        foreach ([81, 82, 83] as $id) {
            Tag::create(['id' => $id, 'name' => 'x']);
            Label::create(['id' => $id, 'name' => 'x']);
        }
        $add($other->id, 81);
        $add($other->id, 82);
        $isShared ? $add($keep->id, 81) : null;
        $merge = Reconcile::merge($keep, $other);
        // The kept record is saved after the check and before any row moves.
        Customer::updated(fn () => $add($other->id, 83));
        expectNothingWritten($pick === null ? $merge : $merge->pick($first, $pick), StaleMerge::class, Customer::class." {$keep->id}");
    })->with([
        'child rows' => ['comments', ['body'], 'comments[x81]', fn (int $customer, int $n) => DB::table('comments')->insert(['commentable_type' => Customer::class, 'commentable_id' => $customer, 'body' => "x{$n}"])],
        'pivot rows' => ['tags', null, 'tags[81]', fn (int $customer, int $n) => DB::table('customer_tag')->insert(['customer_id' => $customer, 'tag_id' => $n])],
        'morph pivot rows' => ['labels', null, 'labels[81]', fn (int $customer, int $n) => DB::table('labelables')->insert(['labelable_type' => Customer::class, 'labelable_id' => $customer, 'label_id' => $n])],
    ])->with([
        'that all move' => [false, null, Shared::Leave],
        'one of which stays' => [false, Choice::Leave, Shared::Leave],
        'one of which is shared and stays' => [true, null, Shared::Leave],
        'one of which is shared and deleted' => [true, null, Shared::Delete],
    ])->with(['in bulk' => [false], 'row by row' => [true]]);

    it('notices a new row when none moves, or when a later relation adds it', function (Closure $configure, ?string $leave, Closure $late) {
        [$keep, $other] = storedCustomers($configure, other: ['phone' => '06']);
        DB::table('orders')->insert(['id' => 71, 'customer_id' => $other->id, 'status' => 'a']);
        $other->comments()->create(['body' => 'x']);
        $merge = Reconcile::merge($keep, $other);
        $late(fn () => DB::table('orders')->insert(['customer_id' => $other->id, 'status' => 'new']));
        expectNothingWritten($leave === null ? $merge : $merge->pick($leave, Choice::Leave), StaleMerge::class);
    })->with([
        'none moves' => [fn (Reconciliation $r) => $r->relation('orders'), 'orders[71]', fn (Closure $add) => Customer::updated($add)],
        'a later relation adds it' => [fn (Reconciliation $r) => $r->relation('orders', rowByRow: true)->relation('comments', rowByRow: true), null, fn (Closure $add) => Comment::saved($add)],
    ]);

    it('notices a second row with the key of one that the plan has', function (bool $hasStringKeys, Shared $shared) {
        $add = twoLinks(isPivot: true, hasStringKeys: $hasStringKeys);
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('owned', shared: $shared)->relation('comments', ['body'], Shared::Delete));
        $add($keep->id, null, 1);
        $add($other->id, null, 1);
        array_map(fn (Customer $customer) => $customer->comments()->create(['body' => 'x']), [$keep, $other]);
        $merge = Reconcile::merge($keep, $other);
        // The comment goes after the rows of the first relation are written.
        Comment::deleted(fn () => $add($other->id, null, 1));
        expectNothingWritten($merge, StaleMerge::class);
    })->with(['integer keys' => [false], 'string keys' => [true]])->with(['that stays' => [Shared::Leave], 'that is deleted' => [Shared::Delete]]);

    it('counts a paired row that is only soft-deleted as expected', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status'], Shared::Delete));
        foreach ([$keep, $other] as $customer) {
            $customer->orders()->createMany([['status' => 'open'], ['status' => 'paid', 'deleted_at' => '2026-01-01 00:00:00']]);
        }
        Reconcile::merge($keep, $other)->apply();
        expect(Order::withTrashed()->where('customer_id', $other->id)->count())->toBe(2)->and($other->fresh()->trashed())->toBeTrue();
    });

    it('stops and rolls back', function (Closure $configure, Closure $give, Closure $meanwhile, ?string $leave) {
        [$keep, $other] = storedCustomers($configure, other: ['phone' => '06']);
        $give($keep, $other);
        $merge = Reconcile::merge($keep, $other);
        // The kept record is saved after the check and before any row moves.
        Customer::updated(fn () => $meanwhile($other));
        expectNothingWritten($leave === null ? $merge : $merge->pick($leave, Choice::Leave), StaleMerge::class, Customer::class." {$keep->id}");
    })->with([
        'a row added to the ones that all move' => [
            fn (Reconciliation $r) => $r->relation('orders'),
            fn (Customer $keep, Customer $other) => $other->orders()->create(['status' => 'a']),
            fn (Customer $other) => DB::table('orders')->insert(['customer_id' => $other->id, 'status' => 'new']),
            null,
        ],
        'a first row added' => [
            fn (Reconciliation $r) => $r->relation('orders'),
            fn () => null,
            fn (Customer $other) => DB::table('orders')->insert(['customer_id' => $other->id, 'status' => 'new']),
            null,
        ],
        'a row gone from the ones that all move' => [
            fn (Reconciliation $r) => $r->relation('orders'),
            fn (Customer $keep, Customer $other) => $other->orders()->create(['status' => 'a']),
            fn () => DB::table('orders')->delete(),
            null,
        ],
        'a row gone from the ones that move next to one that stays' => [
            fn (Reconciliation $r) => $r->relation('orders'),
            fn (Customer $keep, Customer $other) => $other->orders()->createMany([['id' => 71, 'status' => 'a'], ['id' => 72, 'status' => 'b']]),
            fn () => DB::table('orders')->delete(72),
            'orders[71]',
        ],
        'a row gone that is saved by itself' => [
            fn (Reconciliation $r) => $r->relation('orders', rowByRow: true),
            fn (Customer $keep, Customer $other) => $other->orders()->create(['status' => 'a']),
            fn () => DB::table('orders')->delete(),
            null,
        ],
        'a row added to the ones that are saved by themselves' => [
            fn (Reconciliation $r) => $r->relation('orders', rowByRow: true),
            fn (Customer $keep, Customer $other) => $other->orders()->create(['status' => 'a']),
            fn (Customer $other) => DB::table('orders')->insert(['customer_id' => $other->id, 'status' => 'new']),
            null,
        ],
        'a pivot row added' => [
            fn (Reconciliation $r) => $r->relation('tags'),
            fn (Customer $keep, Customer $other) => $other->tags()->attach([Tag::create(['name' => 'x'])->id]) ?? Tag::create(['id' => 9, 'name' => 'y']),
            fn (Customer $other) => DB::table('customer_tag')->insert(['customer_id' => $other->id, 'tag_id' => 9]),
            null,
        ],
        'a paired row gone' => [
            fn (Reconciliation $r) => $r->relation('profile', shared: Shared::Delete),
            fn (Customer $keep, Customer $other) => array_map(fn (Customer $customer) => $customer->profile()->create(['bio' => 'x']), [$keep, $other]),
            fn (Customer $other) => DB::table('profiles')->where('customer_id', $other->id)->delete(),
            null,
        ],
        'a paired pivot row gone' => [
            fn (Reconciliation $r) => $r->relation('tags', shared: Shared::Delete),
            fn (Customer $keep, Customer $other) => ($tag = Tag::create(['name' => 'x'])) && array_map(fn (Customer $customer) => $customer->tags()->attach($tag), [$keep, $other]),
            fn (Customer $other) => DB::table('customer_tag')->where('customer_id', $other->id)->delete(),
            null,
        ],
    ]);
});

describe('the transaction', function () {
    it('locks both records with one query, in the order of their keys', function (bool $turned) {
        showLocks();
        [$keep, $other] = $turned ? array_reverse(storedCustomers()) : storedCustomers();
        expect(queriesInside(Reconcile::merge($keep, $other))[0])->toBe('select "'.implode('", "', Schema::getColumnListing('customers')).'" from "customers" where "id" in (?, ?) order by "id" asc /* for update */');
    })->with(['one way' => [false], 'the other way' => [true]]);

    it('locks every row it decides on', function (Closure $make, array $reads) {
        showLocks();
        $selects = array_values(preg_grep('/^select/', queriesInside($make())));
        expect(count($selects))->toBeGreaterThan(3)->and(array_values(preg_grep('#/\* for update \*/#', $selects, PREG_GREP_INVERT)))->toBe([]);

        // So that a case can't pass because it doesn't get to the read it is about.
        foreach ($reads as $read) {
            expect(preg_grep($read, $selects))->not->toBe([], $read);
        }
    })->with([
        'every kind of relation' => [function () {
            [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->ignoreLink('invoices', 'customer_id')
                ->relation('orders', rowByRow: true)->relation('tags', shared: Shared::Delete)->relation('addresses', ['line_1'], Shared::Delete)
                ->relation('profile')->relation('comments')->relation('avatar')->relation('labels', rowByRow: true), other: ['phone' => '06', 'email' => 'a@x.nl']);
            [$tag, $label] = [Tag::create(['name' => 'x']), Label::create(['name' => 'x'])];
            foreach ([$keep, $other] as $customer) {
                $customer->tags()->attach($tag);
                $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
                $customer->comments()->create(['body' => 'x']);
            }
            $other->orders()->create(['status' => 'open']);
            $other->labels()->attach($label);

            return Reconcile::merge($keep, $other);
        }, ['/"invoices"/', '/from "orders"/', '/"customer_tag"/', '/as "moving"/', '/"labelables"/', '/"customers" where .*"email" = /']],
        'a value that another record holds' => [function () {
            Vendor::resolveRelationUsing('merged', fn (Vendor $vendor) => $vendor->hasMany(Vendor::class, 'merged_into_id'));
            [$keep, $other] = twoVendors(['region' => 'south'], ['email' => 'a@x.nl', 'merged_into_id' => 77], fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('merged'));
            Vendor::create(vendorRow(email: 'a@x.nl', region: 'south'));

            return Reconcile::merge($keep, $other);
        }, ['/count.*"email" = .*"region" = /', '/^select "id" from .*"email" = .*limit 1/', '/exists.*"merged_into_id" = /']],
        'a link to itself, and a value that rows point at' => [function () {
            [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), ['code' => 'a'], ['code' => 'b']);
            $other->update(['referrer_id' => Member::create(['name' => 'c'])->id]);

            return Reconcile::merge($keep, $other)->pick('code', Choice::Take);
        }, ['/"member_badges"/', '/"members" where "id" in .*"id" = .*limit 1/']],
        'a field that an event takes off the record' => [function () {
            Customer::retrieved(fn (Customer $customer) => $customer->offsetUnset('phone'));

            return Reconcile::merge(...storedCustomers(other: ['phone' => '06', 'nickname' => 'x']));
        }, ['/^select "phone" from/']],
        'a type without a relation' => [
            fn () => Reconcile::merge(...twoTopics(fn (Reconciliation $r) => $r->relation('posts'))),
            ['/count.*"topicable_type" != /', '/distinct "topicable_type"/'],
        ],
        'a pivot row that two relations hold' => [function () {
            Schema::table('customer_tag', fn (Blueprint $table) => $table->foreignId('giver_id')->nullable()->constrained('customers'));
            Customer::resolveRelationUsing('givenTags', fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'customer_tag', 'giver_id'));
            [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('tags', shared: Shared::Delete)->relation('givenTags'));
            $tag = Tag::create(['name' => 'x']);
            $keep->tags()->attach($tag);
            $other->tags()->attach($tag, ['giver_id' => $other->id]);

            return Reconcile::merge($keep, $other);
        }, ['/"customer_id" = .*"giver_id" = /']],
    ]);

    it('locks nothing for a preview or a diff', function () {
        showLocks();
        [$keep, $other] = storedCustomers(other: ['email' => 'a@x.nl']);
        $other->orders()->create(['status' => 'open']);
        DB::enableQueryLog();
        $merge = Reconcile::merge($keep, $other);
        $merge->preview();
        Reconcile::diff($keep, $other);
        $queries = array_column(DB::getQueryLog(), 'query');
        expect(count($queries))->toBeGreaterThan(10)->and(preg_grep('/for update/', $queries))->toBe([]);
    });

    it('reads nothing about the schema while the records are locked', function (Closure $make) {
        [$keep, $other] = $make();
        $data = Reconcile::merge($keep, $other)->toArray();
        $merge = ModelMerge::fromArray($data);
        app()->forgetScopedInstances();
        $inside = queriesInside($merge);
        expect(count($inside))->toBeGreaterThan(3)->and(preg_grep('/pragma|sqlite_(master|schema)/i', $inside))->toBe([]);
    })->with([
        'every kind of relation' => [function () {
            [$keep, $other] = storedCustomers(other: ['phone' => '06', 'email' => 'a@x.nl']);
            foreach ([$keep, $other] as $customer) {
                $customer->orders()->create(['status' => 'open']);
                $customer->addresses()->create(['line_1' => "Main {$customer->id}", 'city' => 'x']);
                $customer->comments()->create(['body' => 'x']);
                $customer->tags()->attach(Tag::create(['name' => 'x']));
                $customer->labels()->attach(Label::create(['name' => 'x']));
            }

            return [$keep, $other];
        }],
        'a connection of its own, without foreign keys' => [function () {
            config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
            Schema::connection('second')->create('vendors', function (Blueprint $table) {
                $table->id();
                $table->string('email')->nullable()->unique();
                $table->integer('merged_into_id')->nullable();
            });
            Vendor::$configure = fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id')->ignore('name', 'slug', 'region');
            $vendor = fn (?string $email): Vendor => tap((new Vendor)->setConnection('second')->fill(['email' => $email]))->save();

            return [$vendor(null), $vendor('a@x.nl')];
        }],
        'marking' => [fn () => twoMembers(fn (Reconciliation $r) => $r->relation('referrals')->relation('friends')->relation('homeGames'), other: ['code' => 'x'])],
        'deleting' => [fn () => twoVendors([], [], fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('contacts')->relation('files'))],
        'related rows to delete' => [function () {
            [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('tags', shared: Shared::Delete)->relation('addresses', ['line_1'], Shared::Delete));
            $tag = Tag::create(['name' => 'x']);
            foreach ([$keep, $other] as $customer) {
                $customer->tags()->attach($tag);
                $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
            }

            return [$keep, $other];
        }],
    ]);

    it('rolls back with the transaction around it, and fires nothing', function () {
        Event::fake([RecordsMerged::class]);
        [$keep, $other] = storedCustomers(other: ['phone' => '06']);
        $other->orders()->create(['status' => 'open']);
        $before = everyRow();
        DB::beginTransaction();
        Reconcile::merge($keep, $other)->apply();
        DB::rollBack();
        // A later commit must not bring the event back.
        DB::transaction(fn () => null);
        expect(everyRow())->toBe($before);
        Event::assertNotDispatched(RecordsMerged::class);
    });

    it('leaves the transaction around it usable when it stops', function () {
        [$keep, $other] = storedCustomers();
        Invoice::create(['customer_id' => $other->id]);
        DB::transaction(function () use ($keep, $other) {
            Tag::create(['name' => 'before']);
            expect(fn () => Reconcile::merge($keep, $other)->apply())->toThrow(MergeBlocked::class);
            Tag::create(['name' => 'after']);
        });
        expect(Tag::query()->pluck('name')->all())->toBe(['before', 'after'])->and($other->fresh()->trashed())->toBeFalse();
    });

    it('writes related rows over the connection of the records, also when their model names it another way', function (bool $rowByRow, bool $fail) {
        $file = tempnam(sys_get_temp_dir(), 'reconcile');
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => true, 'busy_timeout' => 100]);
        $migration = dirname(__DIR__, 2).'/database/migrations/2026_12_14_000000_create_fixture_tables.php';
        DB::usingConnection('second', fn () => (require $migration)->up());
        Customer::resolveRelationUsing('fixedInvoices', fn (Customer $customer) => new HasMany(
            (new Invoice)->setConnection('second')->newQuery(), $customer, 'invoices.customer_id', 'id',
        ));
        Customer::resolveRelationUsing('fixedComments', fn (Customer $customer) => new MorphMany(
            (new Comment)->setConnection('second')->newQuery(), $customer, 'comments.commentable_type', 'comments.commentable_id', 'id',
        ));
        Customer::$configure = fn (Reconciliation $r) => $r->relation('fixedInvoices', rowByRow: $rowByRow)->relation('fixedComments', rowByRow: $rowByRow);
        $name = method_exists(Connection::class, 'getDirectPdo') ? 'second::direct' : 'second::write';
        [$keep, $other] = array_map(fn (string $value): Customer => tap((new Customer)->setConnection($name)->fill(['name' => $value, 'phone' => $value === 'b' ? '06' : null]))->save(), ['a', 'b']);
        DB::connection('second')->table('invoices')->insert(['customer_id' => $other->id]);
        DB::connection('second')->table('comments')->insert(['commentable_type' => Customer::class, 'commentable_id' => $other->id, 'body' => 'x']);
        $fail ? Customer::deleting(fn () => throw new RuntimeException('boom')) : null;

        try {
            $fail
                ? expect(fn () => Reconcile::merge($keep, $other)->apply())->toThrow(RuntimeException::class, 'boom')
                // The schema is read per name of a connection, and has to be known before the records are locked.
                : expect(preg_grep('/pragma/i', queriesInside(Reconcile::merge($keep, $other))))->toBe([]);
            expect(DB::connection('second')->table('invoices')->pluck('customer_id')->all())->toBe([$fail ? $other->id : $keep->id])
                ->and(DB::connection('second')->table('comments')->pluck('commentable_id')->all())->toBe([$fail ? $other->id : $keep->id]);
        } finally {
            unlink($file);
        }
    })->with(['in bulk' => [false], 'row by row' => [true]])->with(['done' => [false], 'rolled back' => [true]]);
});

describe('what comes out', function () {
    it('leaves the records it was given as they were', function () {
        [$keep, $other] = storedCustomers(other: ['phone' => '06', 'email' => 'a@x.nl']);
        $before = [$keep->getAttributes(), $other->getAttributes(), $keep->getRawOriginal(), $other->getRawOriginal()];
        Reconcile::merge($keep, $other)->apply();
        expect([$keep->getAttributes(), $other->getAttributes(), $keep->getRawOriginal(), $other->getRawOriginal()])->toBe($before)
            ->and($other->exists)->toBeTrue()->and($other->trashed())->toBeFalse();
    });

    it('fires RecordsMerged with both records as they are after the merge', function (Closure $make, Closure $check) {
        $events = [];
        Event::listen(RecordsMerged::class, function (RecordsMerged $event) use (&$events) {
            $events[] = $event;
        });
        [$keep, $other] = $make();
        $result = Reconcile::merge($keep, $other)->apply();
        expect($events)->toHaveCount(1)->and($events[0]->result)->toBe($result)
            ->and($events[0]->kept->getAttributes())->toBe($keep->fresh()->getAttributes())
            ->and($events[0]->kept->isDirty())->toBeFalse()->and($events[0]->retired->getKey())->toBe($other->getKey());
        $check($events[0]->retired, $other);
    })->with([
        'soft-deleted' => [
            fn () => storedCustomers(other: ['phone' => '06', 'email' => 'a@x.nl']),
            fn (Customer $retired, Customer $other) => expect($retired->getAttributes())->toBe($other->fresh()->getAttributes())->and($retired->trashed())->toBeTrue(),
        ],
        'marked' => [
            fn () => twoMembers(other: ['code' => 'x']),
            fn (Member $retired, Member $other) => expect($retired->getAttributes())->toBe($other->fresh()->getAttributes())->and($retired->merged_into_id)->not->toBeNull(),
        ],
        'deleted' => [
            fn () => twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete), other: ['code' => 'x']),
            fn (Member $retired, Member $other) => expect($retired->exists)->toBeFalse()->and([$retired->name, $retired->code])->toBe(['b', null])->and($other->fresh())->toBeNull(),
        ],
    ]);

    it('reports the kept record as the events of its rows left it', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true), other: ['phone' => '06']);
        $other->orders()->create(['status' => 'open']);
        Order::saved(fn (Order $order) => Customer::query()->whereKey($order->customer_id)->update(['phone' => '07']));
        $kept = null;
        Event::listen(RecordsMerged::class, function (RecordsMerged $event) use (&$kept) {
            $kept = $event->kept;
        });
        $result = Reconcile::merge($keep, $other)->apply();
        expect($kept->phone)->toBe('07')->and($result->fieldsWritten)->toBe(['phone' => ['from' => null, 'to' => '07']]);
    });

    it('gives the model events of the other record what is stored by then', function () {
        [$keep, $other] = storedCustomers(other: ['email' => 'a@x.nl']);
        $seen = null;
        Customer::deleting(function (Customer $customer) use (&$seen) {
            $seen = $customer->email;
            $customer->nickname = 'gone';
            $customer->saveQuietly();
        });
        Reconcile::merge($keep, $other)->apply();
        $retired = DB::table('customers')->find($other->id);
        expect($seen)->toBeNull()->and([$retired->email, $retired->nickname, $retired->deleted_at !== null])->toBe([null, 'gone', true])
            ->and(DB::table('customers')->find($keep->id)->email)->toBe('a@x.nl');
    });

    it('touches a record that is marked', function () {
        $this->travelTo('2026-01-01 10:00:00');
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into_id'));
        $this->travelTo('2026-02-02 10:00:00');
        $result = Reconcile::merge($keep, $other)->apply();
        expect((array) DB::table('customers')->find($other->id))->toMatchArray(['merged_into_id' => $keep->id, 'updated_at' => '2026-02-02 10:00:00', 'deleted_at' => null])
            ->and($result->retired)->toBe(Retire::Mark);
    });

    it('turns the result into a plain array', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders')->relation('addresses', ['line_1'], Shared::Delete)->relation('profile'), other: ['email' => 'a@x.nl']);
        [$one, $two] = $other->orders()->createMany([['status' => 'a'], ['status' => 'b']])->all();
        $addresses = array_map(fn (Customer $customer): Address => $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']), [$keep, $other]);
        $profiles = array_map(fn (Customer $customer): Profile => $customer->profile()->create(['bio' => 'x']), [$keep, $other]);
        $result = Reconcile::merge($keep, $other)->pick("orders[{$two->id}]", Choice::Leave)->apply();
        expect($result->toArray())->toBe([
            'class' => Customer::class,
            'keptKey' => $keep->id,
            'retiredKey' => $other->id,
            'fieldsWritten' => ['email' => ['from' => null, 'to' => 'a@x.nl']],
            'uniqueValuesMoved' => ['email' => 'a@x.nl'],
            'moved' => ['orders' => [(string) $one->id], 'addresses' => [], 'profile' => []],
            'leftBehind' => ['orders' => [['key' => (string) $two->id, 'reason' => 'picked']], 'addresses' => [], 'profile' => [['key' => (string) $profiles[1]->id, 'reason' => 'paired']]],
            'deleted' => ['orders' => [], 'addresses' => [(string) $addresses[1]->id], 'profile' => []],
            'retired' => 'soft_delete',
        ]);
    });
});

describe('a column that a query has to name', function () {
    it('takes its value before the other record is deleted', function () {
        Event::fake([RecordsMerged::class]);
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->retire(Retire::Delete), other: ['phone' => '06']);
        leaveOut('customers', 'phone');
        $result = Reconcile::merge($keep, $other)->apply();
        expect(DB::table('customers')->where('id', $keep->id)->value('phone'))->toBe('06')
            ->and(DB::table('customers')->where('id', $other->id)->exists())->toBeFalse()
            ->and($result->fieldsWritten['phone'])->toBe(['from' => null, 'to' => '06']);
        Event::assertDispatched(RecordsMerged::class, fn (RecordsMerged $event): bool => [$event->kept->phone, $event->retired->phone] === ['06', '06']);
    });

    it('moves its value when it has to be unique', function () {
        [$keep, $other] = twoVendors([], ['email' => 'a@x.nl']);
        leaveOut('vendors', 'email');
        $result = Reconcile::merge($keep, $other)->apply();
        expect(DB::table('vendors')->whereIn('id', [$keep->id, $other->id])->orderBy('id')->pluck('email')->all())->toBe(['a@x.nl', null])
            ->and($result->uniqueValuesMoved)->toBe(['email' => 'a@x.nl']);
    });

    it('finds the conflict that its value makes', function (string $table, string $column, ConflictKind $kind, Closure $make) {
        $merge = $make(fn () => leaveOut($table, $column));
        expect(array_column($merge->preview()->conflicts, 'kind'))->toContain($kind);
        expectNothingWritten($merge, MergeBlocked::class);
    })->with([
        'in a unique index' => ['vendors', 'region', ConflictKind::UniqueValueHeldElsewhere, function (Closure $leaveOut) {
            [$keep, $other] = twoVendors(['region' => 'south'], ['email' => 'a@x.nl']);
            Vendor::create(vendorRow(email: 'a@x.nl', region: 'south'));
            $leaveOut();

            return Reconcile::merge($keep, $other);
        }],
        'in a link to itself' => ['members', 'referrer_id', ConflictKind::SelfLink, function (Closure $leaveOut) {
            [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('members', 'referrer_id'));
            $other->update(['referrer_id' => $keep->id]);
            $leaveOut();

            return Reconcile::merge($keep, $other);
        }],
        'where rows point at it' => ['members', 'code', ConflictKind::UniqueValueReferenced, function (Closure $leaveOut) {
            [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->ignoreLink('member_badges', 'member_code'), other: ['code' => 'b']);
            DB::table('member_badges')->insert(['member_code' => 'b']);
            $leaveOut();

            return Reconcile::merge($keep, $other);
        }],
    ]);

    it('sees that a record is retired', function (Closure $make) {
        [$keep, $other] = $make();
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(CannotMerge::class, 'the other record is already retired');
    })->with([
        'by a mark' => [function () {
            $vendors = twoVendors([], ['merged_into_id' => 77]);
            leaveOut('vendors', 'merged_into_id');

            return $vendors;
        }],
        'by a soft delete' => [function () {
            $customers = storedCustomers(other: ['deleted_at' => '2026-01-01 00:00:00']);
            leaveOut('customers', 'deleted_at');

            return $customers;
        }],
        'when an event takes the mark off the record' => [function () {
            Vendor::retrieved(fn (Vendor $vendor) => $vendor->offsetUnset('merged_into_id'));

            return twoVendors([], ['merged_into_id' => 77]);
        }],
        'when an event takes the soft delete off the record' => [function () {
            Customer::retrieved(fn (Customer $customer) => $customer->offsetUnset('deleted_at'));
            $make = fn (array $values): Customer => Customer::create(['name' => 'x', ...$values]);

            return [$make([]), $make(['deleted_at' => '2026-01-01 00:00:00'])];
        }],
    ]);

    it('gives the events of related rows every column', function (string $relation, Closure $give, string $table, string $column, string $event) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation($relation, shared: Shared::Delete, rowByRow: true));
        $row = $give($keep, $other);
        leaveOut($table, $column);
        $seen = [];
        Event::listen("eloquent.{$event}: ".$row, function (Model $row) use (&$seen, $column) {
            $seen[] = $row->getAttributes()[$column] ?? 'missing';
        });
        Reconcile::merge($keep, $other)->apply();
        expect($seen)->toBe(['x']);
    })->with([
        'child rows that move' => ['orders', function (Customer $keep, Customer $other) {
            $other->orders()->create(['status' => 'x']);

            return Order::class;
        }, 'orders', 'status', 'saving'],
        'a child row that is deleted' => ['profile', function (Customer $keep, Customer $other) {
            $keep->profile()->create(['bio' => 'y']);
            $other->profile()->create(['bio' => 'x']);

            return Profile::class;
        }, 'profiles', 'bio', 'deleting'],
        'pivot rows that move' => ['castTags', function (Customer $keep, Customer $other) {
            $other->tags()->attach(Tag::create(['name' => 'x']), ['role' => 'x']);

            return CastTag::class;
        }, 'customer_tag', 'role', 'saving'],
    ]);

    it('leaves a paired row alone that was soft-deleted before', function (Closure $hide) {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', ['status'], Shared::Delete));
        $keep->orders()->create(['status' => 'open', 'deleted_at' => '2026-01-01 00:00:00']);
        $row = $other->orders()->create(['status' => 'open', 'deleted_at' => '2026-01-01 00:00:00']);
        $hide();
        $result = Reconcile::merge($keep, $other)->apply();
        expect($result->deleted['orders'])->toBe([(string) $row->id])->and(DB::table('orders')->where('id', $row->id)->value('deleted_at'))->toBe('2026-01-01 00:00:00');
    })->with([
        'left out of select *' => [fn () => leaveOut('orders', 'deleted_at')],
        'taken off by an event' => [fn () => Order::retrieved(fn (Order $order) => $order->offsetUnset('deleted_at'))],
    ]);

    it('names every column, for the plan and under the lock', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true)->relation('tags', rowByRow: true)
            ->relation('addresses', ['line_1'], Shared::Delete), other: ['phone' => '06', 'email' => 'a@x.nl']);
        $other->orders()->create(['status' => 'open']);
        $other->tags()->attach(Tag::create(['name' => 'x']));
        foreach ([$keep, $other] as $customer) {
            $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']);
        }
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $data = Reconcile::merge($keep, $other)->toArray();
        ModelMerge::fromArray($data)->apply();
        $columns = '"'.implode('", "', Schema::getColumnListing('customers')).'"';
        $records = array_values(preg_grep('/^select "id", "name", .* from "customers"/', $queries));
        expect(preg_grep('/^select ("\w+"\.)?\*/', $queries))->toBe([])
            // Twice for each plan, then locked: for the check, to retire the other one and for what is stored in the end.
            ->and(count($records))->toBe(7)->and(array_unique(array_map(fn (string $sql): string => strstr($sql, ' from', true), $records)))->toBe(["select {$columns}"]);
    });

    it('reads and compares a column whose name Laravel takes apart, and keeps the value there', function (string $column) {
        $name = '"'.str_replace('"', '""', $column).'"';
        DB::statement("alter table customers add column {$name} varchar");
        [$keep, $other] = storedCustomers(other: ['phone' => '06']);
        DB::statement("update customers set {$name} = 'value ' || id");
        $merge = Reconcile::merge($keep, $other);
        $merge->apply();
        $stored = (array) DB::table('customers')->find($keep->id);
        expect($merge->picks()[$column])->toBe('keep')->and($stored['phone'])->toBe('06')->and($stored[$column])->toBe("value {$keep->id}");
    })->with(['old.phone', 'phone as was', 'phone->old', 'say "hi"', '2024']);

    it('never writes to column 0 what it takes from column 3', function (Closure $make, string $table) {
        foreach (range(0, 3) as $hour) {
            DB::statement("alter table {$table} add column \"{$hour}\" varchar");
        }
        [$keep, $other] = $make(fn (Reconciliation $r) => $r->retire(Retire::Delete));
        DB::statement("update {$table} set \"0\" = 'kept' where id = {$keep->id}");
        DB::statement("update {$table} set \"3\" = 'taken' where id = {$other->id}");
        $before = everyRow();
        expect(fn () => Reconcile::merge($keep, $other)->apply())->toThrow(CannotMerge::class, 'the column 3,')
            ->and(everyRow())->toBe($before);
    })->with([
        'a model with timestamps' => [fn (Closure $configure) => storedCustomers($configure), 'customers'],
        'a model without' => [fn (Closure $configure) => twoVendors([], [], $configure), 'vendors'],
    ]);

    it('refuses to write one when the plan is made', function (string $column, string $index) {
        DB::statement("alter table customers add column \"{$column}\" varchar");
        DB::statement("create {$index} index odd_name on customers (\"{$column}\")");
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->retire(Retire::Delete), ['phone' => '06'], ['phone' => '07']);
        $refuses = fn (Closure $plan) => expect($plan)->toThrow(function (CannotMerge $e) use ($column, $keep, $other) {
            expect($e->getMessage())->toContain(Customer::class." {$keep->id}", Customer::class." {$other->id}", "the column {$column},")
                // There is no plan to pick on when the pick policy takes it.
                ->toEndWith('leave the column out with ignore(), or keep the value of the kept record there: with a pick policy, or with a pick on a plan that you have.');
        });
        DB::statement("update customers set \"{$column}\" = 'old' where id = {$other->id}");
        $before = everyRow();
        // Taken because the kept record has nothing there.
        $refuses(fn () => Reconcile::merge($keep, $other));
        expect(everyRow())->toBe($before);

        DB::statement("update customers set \"{$column}\" = 'kept' where id = {$keep->id}");
        $merge = Reconcile::merge($keep, $other);
        $refuses(fn () => $merge->pick($column, Choice::Take));
        $refuses(fn () => $merge->withPicks([$column => 'take']));
        $refuses(fn () => $merge->pickUsing(fn () => Choice::Take));
        $refuses(fn () => ModelMerge::fromArray(['picks' => [$column => 'take']] + $merge->toArray()));
        expect($merge->pick($column, Choice::Keep)->apply()->fieldsWritten)->toBe([])
            ->and(((array) DB::table('customers')->find($keep->id))[$column])->toBe('kept');
    })->with(['old.phone', 'phone->old', 'phone as was', 'phone AS was', '2024', '0', '-5'])->with(['plain' => [''], 'unique' => ['unique']]);

    it('still moves a row that is named by a value with a dot', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('addresses', ['line_1']));
        $address = $other->addresses()->create(['line_1' => 'Main 1.b', 'city' => 'x']);
        $merge = Reconcile::merge($keep, $other);
        expect(array_keys($merge->picks()))->toContain('addresses[Main 1.b]')->and($merge->apply()->moved['addresses'])->toBe([(string) $address->id]);
    });

    it('goes by the picks of a plan that was made with another policy', function () {
        DB::statement('alter table customers add column "old.phone" varchar');
        [$keep, $other] = storedCustomers();
        DB::statement("update customers set \"old.phone\" = 'old' where id = {$other->id}");
        $policy = app(PickPolicy::class);
        app()->instance(PickPolicy::class, new class implements PickPolicy
        {
            public function choose(Change $change, Sameness $sameness): Choice
            {
                return Choice::Keep;
            }
        });
        $merge = Reconcile::merge($keep, $other);
        // This one takes what the kept record doesn't have.
        app()->instance(PickPolicy::class, $policy);
        ModelMerge::fromArray($merge->toArray())->apply();
        expect(((array) DB::table('customers')->find($keep->id))['old.phone'])->toBeNull()->and($other->fresh()->trashed())->toBeTrue();
    });

    it('refuses to retire a record through one', function (Closure $make, string $column) {
        [$keep, $other] = $make($column);
        $before = everyRow();
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(function (CannotMerge $e) use ($keep, $column) {
            expect($e->getMessage())->toContain($keep::class, "the column {$column},");
        })->and(everyRow())->toBe($before);
    })->with([
        'by a mark' => [function (string $column) {
            DB::statement("alter table vendors add column \"{$column}\" integer");

            return twoVendors([], [], fn (Reconciliation $r) => $r->retire(Retire::Mark, $column));
        }],
        'by a soft delete' => [function (string $column) {
            DB::statement("alter table customers add column \"{$column}\" datetime");
            $model = new class extends Customer
            {
                public static string $deletedAt;

                protected $table = 'customers';

                public function getDeletedAtColumn(): string
                {
                    return self::$deletedAt ?? 'deleted_at';
                }
            };
            $model::$deletedAt = $column;

            return array_map(fn (int $n): Customer => $model->newFromBuilder(DB::table('customers')->where('id', DB::table('customers')->insertGetId(['name' => "c{$n}"]))->sole()), [1, 2]);
        }],
    ])->with(['old.retired', '3']);

    it('refuses to move rows that link by a number', function (Closure $relation, string $table) {
        DB::statement("alter table {$table} add column \"3\" integer");
        Customer::resolveRelationUsing('odd', $relation);
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('odd'));
        $other->orders()->create(['status' => 'open']);
        $other->tags()->attach(Tag::create(['name' => 'x']));
        DB::statement("update {$table} set \"3\" = {$other->id}");
        $before = everyRow();
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(function (CannotMerge $e) {
            expect($e->getMessage())->toContain(Customer::class, 'the column 3,', 'the relation odd');
        })->and(everyRow())->toBe($before)->and(Reconcile::diff($keep, $other)->find('odd[1]'))->not->toBeNull();
    })->with([
        'child rows' => [fn (Customer $customer) => $customer->hasMany(Order::class, '3'), 'orders'],
        'pivot rows' => [fn (Customer $customer) => $customer->belongsToMany(Tag::class, 'customer_tag', '3'), 'customer_tag'],
    ]);

    it('still moves rows that link by a JSON path', function () {
        twoLinks(isPivot: false, hasStringKeys: false);
        Schema::table('parcels', fn (Blueprint $table) => $table->json('meta')->nullable());
        Customer::resolveRelationUsing('metaParcels', fn (Customer $customer) => $customer->hasMany(Parcel::class, 'meta->customer_id'));
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('metaParcels'));
        DB::table('parcels')->insert(['code' => 1, 'label' => 'x', 'meta' => json_encode(['customer_id' => $other->id])]);
        Reconcile::merge($keep, $other)->apply();
        expect(DB::table('parcels')->value('meta'))->toBe(json_encode(['customer_id' => $keep->id]));
    });

    it('takes a column whose name only looks like a number', function (string $column) {
        DB::statement("alter table customers add column \"{$column}\" varchar");
        [$keep, $other] = storedCustomers();
        DB::statement("update customers set \"{$column}\" = 'x' where id = {$other->id}");
        expect(Reconcile::merge($keep, $other)->apply()->fieldsWritten)->toBe([$column => ['from' => null, 'to' => 'x']])
            ->and(((array) DB::table('customers')->find($keep->id))[$column])->toBe('x');
    })->with(['007', '1e3', '-0', '2024a']);

    it('merges past a column that is called by a number', function () {
        foreach (['customers', 'orders', 'customer_tag'] as $table) {
            DB::statement("alter table {$table} add column \"2024\" varchar");
        }
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true)->relation('castTags', rowByRow: true), other: ['phone' => '06']);
        $other->orders()->create(['status' => 'open']);
        $other->tags()->attach(Tag::create(['name' => 'x']));
        foreach (['customers', 'orders', 'customer_tag'] as $table) {
            DB::statement("update {$table} set \"2024\" = 'x'");
        }
        Reconcile::merge($keep, $other)->apply();
        expect(((array) DB::table('customers')->find($keep->id)))->toMatchArray(['phone' => '06', '2024' => 'x'])
            ->and((array) DB::table('orders')->sole())->toMatchArray(['customer_id' => $keep->id, '2024' => 'x'])
            ->and((array) DB::table('customer_tag')->sole())->toMatchArray(['customer_id' => $keep->id, '2024' => 'x']);
    });

    it('reads a generated column and never writes it', function () {
        Schema::table('customers', fn (Blueprint $table) => $table->string('name_key')->virtualAs('lower(name)'));
        [$keep, $other] = storedCustomers(other: ['name' => 'B']);
        $merge = Reconcile::merge($keep, $other)->pick('name', Choice::Take);
        DB::enableQueryLog();
        $result = $merge->apply();
        $queries = array_column(DB::getQueryLog(), 'query');
        expect(preg_grep('/^select .*"name_key"/', $queries))->not->toBe([])->and(preg_grep('/^update .*name_key/', $queries))->toBe([])
            ->and(array_keys($result->fieldsWritten))->toBe(['name'])
            ->and(DB::table('customers')->where('id', $keep->id)->value('name_key'))->toBe('b');
    });

    it('stops when a column can\'t be read at all', function (Closure $make, string $table, string $column, string $class) {
        $merge = Reconcile::merge(...$make());
        leaveOut($table, $column, alsoByName: true);
        expectNothingWritten($merge, CannotDescribe::class, $class, $column);
        expect(fn () => ModelMerge::fromArray($merge->toArray()))->toThrow(CannotDescribe::class, $column);
    })->with([
        'a field' => [fn () => storedCustomers(other: ['phone' => '06']), 'customers', 'phone', Customer::class],
        'a hidden field' => [fn () => storedCustomers(), 'customers', 'secret', Customer::class],
        'the key' => [fn () => storedCustomers(), 'customers', 'id', Customer::class],
        'a field of a row that pairs' => [function () {
            $customers = storedCustomers(fn (Reconciliation $r) => $r->relation('addresses', ['line_1']));
            array_map(fn (Customer $customer) => $customer->addresses()->create(['line_1' => 'Main 1', 'city' => 'x']), $customers);

            return $customers;
        }, 'addresses', 'city', Address::class],
    ]);

    it('stops before it saves a row that can\'t be read in full', function () {
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('orders', rowByRow: true), other: ['phone' => '06']);
        $other->orders()->create(['status' => 'open']);
        $merge = Reconcile::merge($keep, $other);
        leaveOut('orders', 'archived', alsoByName: true);
        expectNothingWritten($merge, CannotDescribe::class, Order::class, 'archived');
    });

    it('stops when the table has no such column', function (Closure $make, string $column) {
        [$keep, $other] = $make();
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(CannotDescribe::class, $keep::class.": cannot describe {$column}");
    })->with([
        'to mark' => [fn () => twoVendors([], [], fn (Reconciliation $r) => $r->retire(Retire::Mark, 'merged_into')), 'merged_into'],
        'to soft-delete' => [function () {
            $model = new class extends Customer
            {
                public const string DELETED_AT = 'removed_at';

                protected $table = 'customers';
            };

            return array_map(fn (Customer $customer): Customer => $model->newFromBuilder($customer->getAttributes()), storedCustomers(fn () => null));
        }, 'removed_at'],
    ]);

    it('stops when an event takes a compared column off a related row', function () {
        $customers = storedCustomers(fn (Reconciliation $r) => $r->relation('addresses', ['line_1']));
        array_map(fn (Customer $customer) => $customer->addresses()->create(['line_1' => 'Main 1', 'city' => "city of {$customer->id}"]), $customers);
        Address::retrieved(fn (Address $address) => $address->offsetUnset('city'));
        expect(fn () => Reconcile::merge(...$customers))->toThrow(CannotDescribe::class, Address::class.': cannot describe city');
    });

    it('stops when the database names no columns', function () {
        [$keep, $other] = twoVendors([], []);
        $keep->setTable('nowhere');
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(CannotDescribe::class, 'nowhere');
    });
});

describe('relations on another database', function () {
    it('refuses to merge over one, and still compares', function (Closure $relate) {
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
        Schema::connection('second')->create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
        });
        Schema::connection('second')->create('customer_tag', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('tag_id');
        });
        Customer::resolveRelationUsing('remote', $relate);
        [$keep, $other] = storedCustomers(fn (Reconciliation $r) => $r->relation('remote'));
        expect(fn () => Reconcile::merge($keep, $other))->toThrow(function (CannotMerge $e) use ($keep, $other) {
            expect($e->getMessage())->toContain(Customer::class." {$keep->id}", Customer::class." {$other->id}", 'remote', 'second');
        })->and(Reconcile::diff($keep, $other))->toBeInstanceOf(ChangeSet::class);
    })->with([
        'has-many' => [fn (Customer $customer) => new HasMany((new Invoice)->setConnection('second')->newQuery(), $customer, 'invoices.customer_id', 'id')],
        'belongs-to-many' => [fn (Customer $customer) => new BelongsToMany(
            (new Tag)->setConnection('second')->newQuery(), $customer, 'customer_tag', 'customer_id', 'tag_id', 'id', 'id', 'remote',
        )],
    ]);
});

describe('related rows whose key is not unique', function () {
    it('moves them next to the rows that the kept record has', function (string $key, bool $rowByRow, array $mine, bool $inCapitals) {
        [$keep, $other] = customersWithPrefs($key, $mine, ['1', '2'], $rowByRow, inCapitals: $inCapitals);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(DB::table('prefs')->orderBy('label')->pluck('customer_id', 'label')->all())->toBe(array_fill_keys([...$mine, '1', '2'], $keep->id))
            ->and($result->moved)->toBe(['prefs' => $key === 'name' ? ['x', 'x'] : [(string) $other->id, (string) $other->id]]);
    })->with(['a key of their own' => ['name'], 'the link itself' => ['customer_id']])->with(['in bulk' => [false], 'row by row' => [true]])->with([
        'it has none' => [[], false],
        'it has one' => [['0'], false],
        'it has one in capitals' => [['0'], true],
    ]);

    it('leaves the row of a third record alone in bulk', function (string $key) {
        [$keep, $other, $third] = customersWithPrefs($key, ['0'], ['1'], false, hasThird: true);
        Reconcile::merge($keep, $other)->apply();
        expect(DB::table('prefs')->orderBy('label')->pluck('customer_id', 'label')->all())->toBe(['0' => $keep->id, '1' => $keep->id, '3' => $third->id]);
    })->with(['a key of their own' => ['name'], 'the link itself' => ['customer_id']]);

    it('stops when saving a row takes along the one of a third record', function () {
        [$keep, $other] = customersWithPrefs('name', ['0'], ['1'], true, hasThird: true);
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, 'the relation prefs');
    });

    it('goes on when a listener gives the kept record another one', function (string $key) {
        [$keep, $other] = customersWithPrefs($key, ['0'], ['1'], false);
        Customer::deleted(fn () => DB::table('prefs')->insert(['customer_id' => $keep->id, 'name' => 'x', 'label' => 'new']));
        Reconcile::merge($keep, $other)->apply();
        expect(DB::table('prefs')->where('customer_id', $keep->id)->pluck('label')->all())->toBe(['0', '1', 'new']);
    })->with(['a key of their own' => ['name'], 'the link itself' => ['customer_id']]);

    it('counts each of them once, however many there are', function () {
        [$keep, $other] = customersWithPrefs('name', [], array_map(strval(...), range(1, 501)), false);
        Customer::deleted(fn () => DB::table('prefs')->where('label', '1')->delete());
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, 'the relation prefs', 'moved');
    });

    it('stops when one that moved is gone, whatever the kept record had', function (string $key, bool $rowByRow) {
        [$keep, $other] = customersWithPrefs($key, ['0'], ['1', '2'], $rowByRow);
        Customer::deleted(fn () => DB::table('prefs')->where('label', '1')->delete());
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, 'the relation prefs', 'moved');
    })->with(['a key of their own' => ['name'], 'the link itself' => ['customer_id']])->with(['in bulk' => [false], 'row by row' => [true]]);
});

describe('rows that get another key because a second relation links by it', function () {
    it('moves them', function (array $names, bool $rowByRow, Retire $retire) {
        [$keep, $other, $third] = customersWithPassports($names, $rowByRow, $retire);
        $result = Reconcile::merge($keep, $other)->apply();
        expect(DB::table('passports')->orderBy('customer_id')->pluck('holder_id', 'customer_id')->all())->toBe([$keep->id => $keep->id, $third->id => $keep->id])
            ->and($result->moved)->toEqual(['passport' => [(string) $other->id], 'held' => [(string) $other->id, (string) $third->id]]);
    })->with([
        'that one is named first' => [['passport', 'held']],
        'that one is named last' => [['held', 'passport']],
    ])->with(['in bulk' => [false], 'row by row' => [true]])->with([Retire::SoftDelete, Retire::Delete]);

    it('moves them when another row stays', function (array $names, bool $rowByRow) {
        [$keep, $other, $third] = customersWithPassports($names, $rowByRow, Retire::SoftDelete);
        Reconcile::merge($keep, $other)->pick("held[{$third->id}]", Choice::Leave)->apply();
        expect(DB::table('passports')->orderBy('customer_id')->pluck('holder_id', 'customer_id')->all())->toBe([$keep->id => $keep->id, $third->id => $other->id]);
    })->with([
        'that one is named first' => [['passport', 'held']],
        'that one is named last' => [['held', 'passport']],
    ])->with(['in bulk' => [false], 'row by row' => [true]]);

    it('moves a row by the one link and leaves it by the other', function (array $names, bool $rowByRow, bool $isPassportMoving) {
        [$keep, $other, $third] = customersWithPassports($names, $rowByRow, Retire::SoftDelete);
        Reconcile::merge($keep, $other)->pick(...$isPassportMoving ? ["held[{$other->id}]", Choice::Leave] : ['passport', Choice::Keep])->apply();
        expect(DB::table('passports')->orderBy('customer_id')->pluck('holder_id', 'customer_id')->all())
            ->toBe($isPassportMoving ? [$keep->id => $other->id, $third->id => $keep->id] : [$other->id => $keep->id, $third->id => $keep->id]);
    })->with([
        'that one is named first' => [['passport', 'held']],
        'that one is named last' => [['held', 'passport']],
    ])->with(['in bulk' => [false], 'row by row' => [true]])->with(['it gets another key' => [true], 'it keeps its key' => [false]]);

    it('lets them keep it when only another table links by a column of that name', function () {
        [$keep, $other, $third] = customersWithPassports(['held'], false, Retire::SoftDelete);
        Customer::$configure = fn (Reconciliation $r) => $r->relation('orders')->relation('held')->ignoreLink('passports', 'customer_id');
        $other->orders()->create(['status' => 'x']);
        Reconcile::merge($keep, $other)->apply();
        expect(DB::table('passports')->orderBy('customer_id')->pluck('holder_id', 'customer_id')->all())->toBe([$other->id => $keep->id, $third->id => $keep->id]);
    });

    it('stops when one that moved is gone', function (array $names) {
        [$keep, $other] = customersWithPassports($names, false, Retire::SoftDelete);
        Customer::deleted(fn () => DB::table('passports')->where('customer_id', $keep->id)->update(['holder_id' => null]));
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, 'the relation held', 'moved');
    })->with([
        'that one is named first' => [['passport', 'held']],
        'that one is named last' => [['held', 'passport']],
    ]);
});

describe('rows of the own table that go by another column, with a full delete', function () {
    it('lets the other record go when it is one of them', function (string $column) {
        referralsBy($column);
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referralsByColumn', ['name'])->ignore('code')->ignore('region'), ['code' => 'A', 'region' => 'south'], ['code' => 'B', 'region' => 'north']);
        $other->update(['referrer_id' => $other->id]);
        $third = Member::create(['name' => 'c', 'code' => 'C', 'region' => 'north', 'referrer_id' => $other->id]);
        Reconcile::merge($keep, $other)->pick('referrer_id', Choice::Keep)->apply();
        expect(Member::pluck('referrer_id', 'id')->all())->toBe([$keep->id => null, $third->id => $keep->id]);
    })->with(['a unique one' => ['code'], 'one that two rows share' => ['region']]);

    it('lets the other record go when a row that moved looks like it', function (bool $isOfKept) {
        referralsBy('region');
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referralsByColumn', ['name'])->ignore('region'), [], ['region' => 'north']);
        $other->update(['referrer_id' => $isOfKept ? $keep->id : null]);
        $third = Member::create(['name' => 'c', 'region' => 'north', 'referrer_id' => $other->id]);
        $merge = Reconcile::merge($keep, $other);
        ($isOfKept ? $merge->pick('referrer_id', Choice::Keep) : $merge)->apply();
        expect(Member::pluck('referrer_id', 'id')->all())->toBe([$keep->id => null, $third->id => $keep->id]);
    })->with(['and it is a row of nobody' => [false], 'and it is a row of the kept record' => [true]]);

    it('stops when a row that moved and looks like it is gone', function (string $column, ?string $referrer) {
        referralsBy($column);
        [$keep, $other] = twoMembers(fn (Reconciliation $r) => $r->retire(Retire::Delete)->relation('referralsByColumn', ['name'])->ignore('code')->ignore('region')->ignore('referrer_id'), [], ['code' => 'B', 'region' => 'north']);
        $other->update(['referrer_id' => ['keep' => $keep->id, 'other' => $other->id][$referrer] ?? null]);
        // Its code reads as the id of the other record.
        $third = Member::create(['name' => 'c', 'code' => (string) $other->id, 'region' => 'north', 'referrer_id' => $other->id]);
        Member::deleted(fn () => DB::table('members')->where('id', $third->id)->update(['referrer_id' => null]));
        expectNothingWritten(Reconcile::merge($keep, $other), CannotMerge::class, 'the relation referralsByColumn', 'moved');
    })->with(['by its code' => ['code'], 'by a region that they share' => ['region']])
        ->with(['the other record is a row of nobody' => [null], 'it is one of the kept record' => ['keep'], 'it is one of its own' => ['other']]);
});
