# Laravel Reconcile

Find what differs between two records by one set of rules, and merge duplicate Eloquent models with their related rows.

## What it does

- **Diff.** Give it two objects of the same class and it lists what differs. Every type has one rule for "the same": `42` and `"42"` are never a change, and `' Jan@X.nl'` and `'jan@x.nl'` are not one once you add the `IgnoreCase` rule.
- **Merge models.** Two customers turn out to be one person. You keep one, and the package moves the orders, tags and other related rows of the other onto it. Then it retires the other.
- **Preview first.** Before it writes, it tells you what moves, what stays and what stops the merge. What it can't see is under [Limits](#limits).
- **Plain classes too.** Readonly data classes get the same diff and merge, with no model and no database.

It does not find duplicates (you say which two records are one), and it does not clean data: rules decide what counts as a change, and a merge writes values as they are stored.

Needs PHP 8.3 and Laravel 12 or 13.

## Install

```bash
composer require iondonos/laravel-reconcile
composer require giggsey/libphonenumber-for-php # only for the Phone rule, which the examples use
```

The config file is optional:

```bash
php artisan vendor:publish --tag=laravel-reconcile-config
```

It holds three settings: `describers` and `default_pick` (see [Your own rules, picks and describers](#your-own-rules-picks-and-describers)), and `type_defaults` (switch off the default rule of a type).

## Small project: models

Add the trait to the model and name the relations that should move. The examples use these tables: `customers` (`name`, `email`, `phone`, soft deletes), `orders` (`customer_id`, `status`), `tags`, and a `customer_tag` pivot with a `role` column.

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Rules\Phone;

class Customer extends Model
{
    use Reconcilable;
    use SoftDeletes;

    public function reconcile(Reconciliation $r): Reconciliation
    {
        return $r
            ->rule('email', new IgnoreCase)
            ->rule('phone', new Phone('NL'))
            ->relation('orders')
            ->relation('tags');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('role');
    }
}
```

The trait is needed: without it `reconcile()` isn't called, and only the model's own fields are compared. A relation you name is a has-many, has-one, morph-many, morph-one, belongs-to-many, morph-to-many or morphed-by-many. Any other type throws `CannotDescribe`.

Say `$keep` is customer 1, `Jan`, without a phone number, with order 1 and tag 1 (`role` is `owner`). `$other` is customer 2, `Jan de Vries`, with the same email and a phone number, orders 2 and 3, tag 1 (`payer`) and tag 2. Merge `$other` into `$keep`:

```php
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Facades\Reconcile;

$merge = Reconcile::merge($keep, $other);

$preview = $merge->preview();
$preview->isBlocked(); // false
$preview->moving;      // ['orders' => ['2', '3'], 'tags' => ['2']]
$preview->staying;     // ['orders' => [], 'tags' => [['key' => '1', 'reason' => 'paired']]]

$merge->picks();       // ['name' => 'keep', 'phone' => 'take', 'orders[1]' => 'keep', 'orders[2]' => 'take', ...]
$merge = $merge->pick('name', Choice::Take); // returns a new plan

$result = $merge->apply();
$result->moved;        // ['orders' => ['2', '3'], 'tags' => ['2']]
$result->retired;      // Retire::SoftDelete
```

What happened:

- By default a field takes the other record's value only when the kept one is empty and the other is not. `phone` was empty on the kept record, so it was taken. `name` differed, so the kept one stayed until you picked `Take`.
- Related rows that only the other record has moved to the kept record, with one `UPDATE` per relation. They are not recreated, and pivot columns go along.
- Tag 1 is on both records, so it is paired. It stays on the other record, and its differing `role` shows in the preview. To delete paired rows instead, use `relation('tags', shared: Shared::Delete)`.
- The other record was soft-deleted. A model without soft deletes must say how to retire it: `->retire(Retire::Mark, 'merged_into_id')` writes the kept key into that column, `->retire(Retire::Delete)` deletes the row. There is no default, because deleting can't be undone. `Retire` and `Shared` are in `IonDonos\Reconcile\Eloquent`.
- Both records are read again inside the transaction. Unsaved changes on `$keep` and `$other` are not part of the merge, and those instances stay as they were: refresh them after `apply()`.

Picks are a path and a choice (`keep`, `take`, `leave`, `delete`), so a plan can go to a page and come back:

```php
use IonDonos\Reconcile\Eloquent\ModelMerge;

$data = $merge->toArray(); // class, connection, keys, fingerprint, picks
$result = ModelMerge::fromArray($data)->apply();
```

`fromArray()` and `apply()` both read the records again. If a compared field of the records or their paired rows changed since the plan was made, or related rows came or went, they throw `StaleMerge` and nothing is written. The array is trusted input: keep it on the server or sign it. The fingerprint shows that data is stale, not who sent it. Your code decides who may merge what.

Take the paths from `picks()`, not from the keys in the preview: with `pairOn` (below), the soft-deleted address `Main 1` has the path `addresses:trashed[Main 1]`, while the preview lists it as `Main 1 (trashed)`.

Two more settings of `Reconciliation`:

- `relation('addresses', pairOn: ['line_1'])` pairs has-many rows on columns, instead of treating each as new. A live and a soft-deleted row never pair.
- `ignore('notes')` leaves a column out. The key, timestamps, soft-delete column, generated columns and `$hidden` attributes are always left out, and `include('api_token')` brings back a hidden one, not the others.

`Reconcile::diff($before, $after)` also works on models and returns the changes without a merge.

## Large project: plain classes

A class whose public properties are promoted constructor parameters needs no base class and no mapping. A list says what it holds in a `@var` doc, and a list item marks its key with `#[Key]` (several marked properties make a composite key).

```php
use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Rules\Phone;

final readonly class OrderData
{
    public function __construct(
        #[Key] public int $id,
        public string $status,
    ) {}
}

final readonly class CustomerData
{
    public function __construct(
        public string $name,
        #[IgnoreCase] public ?string $email,
        #[Phone('NL')] public ?string $phone,
        /** @var list<OrderData> */
        public array $orders,
        /** @var list<string> */
        public array $tags,
    ) {}
}
```

```php
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Facades\Reconcile;

$before = new CustomerData('Jan', 'Jan@Example.nl', '06 12345678', [new OrderData(1, 'open')], ['vip']);
$after = new CustomerData('Jan', 'jan@example.nl', '+31612345678', [new OrderData(1, 'paid'), new OrderData(2, 'open')], ['vip', 'news']);

Reconcile::diff($before, $after)->toArray();
// [
//   ['path' => 'orders[1].status', 'kind' => 'changed', 'old' => 'open', 'new' => 'paid'],
//   ['path' => 'orders[2]', 'kind' => 'added', 'old' => null, 'new' => ['id' => 2, 'status' => 'open']],
//   ['path' => 'tags[news]', 'kind' => 'added', 'old' => null, 'new' => 'news'],
// ]
```

The email and the phone number are not in the list: the rules say they are the same.

`Reconcile::merge($before, $after)` gives a plan with the same picks, and `result()` builds a new `CustomerData` through its constructor. The inputs never change.

```php
$merged = Reconcile::merge($before, $after)
    ->pick('orders[1].status', Choice::Take)
    ->result();
// orders: [OrderData(1, 'paid'), OrderData(2, 'open')], tags: ['vip', 'news']
```

A class it can't describe (`mixed`, a union other than `?T`, an array without a list doc, a list of a class that doesn't exist, a pure enum, no promoted properties at all) throws `CannotDescribe`, which names it. It never guesses.

## The rules

A rule decides what counts as the same. It runs on both sides while comparing and never changes a stored value.

| Type | Same when |
|---|---|
| Text | Equal after trimming, Unicode spaces included. Empty text equals null when the field may be null. |
| Whole number | Equal as numbers: `42` and `"42"`. |
| Decimal | Equal by value: `"10.50"` and `"10.5"`. |
| Yes/no | `true`, `1`, `"1"`, `"true"`, `"yes"` are the same, and so are their opposites. |
| Backed enum | Same backing value, as a case or as the raw value. |
| Date and time | The same moment, to the microsecond, whatever the time zone. |
| JSON | Same after sorting object keys. List order counts. |
| Nested record | Field by field. If one side is null, the whole value is one change. |
| List of records | Paired by key, then compared field by field. A duplicate key is an error. |
| List of plain values | Compared as sets. A duplicate value is an error. |

A value that can't be read as its type throws `UnreadableValue` with the class, the path and the type it got, never the value.

Rules you add to a field, which run in the order you give them:

- `IgnoreCase`: `Jan@X.nl` equals `jan@x.nl`.
- `Phone('NL')`: numbers are compared in E.164 form with their extension, for a default region. Without its package it throws `MissingPackage`.

## Your own rules, picks and describers

**A rule** implements `IonDonos\Reconcile\Core\Rule` (one method, `normalize($value)`). On a model, pass it to `->rule('column', new YourRule)`. On a plain class, make it an attribute.

**A pick policy** decides what every new plan takes. Set it as `default_pick`:

```php
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\FillBlanks;
use IonDonos\Reconcile\Core\PickPolicy;
use IonDonos\Reconcile\Core\Sameness;

final class NeverTakePhone implements PickPolicy
{
    public function __construct(private FillBlanks $fillBlanks) {}

    public function choose(Change $change, Sameness $sameness): Choice
    {
        return $change->path() === 'phone' ? Choice::Keep : $this->fillBlanks->choose($change, $sameness);
    }
}
```

For one plan, use `$merge->pickUsing(fn (Change $change) => Choice::Take)`. That asks only where there is something to choose, while a policy is also asked about a row that can only be kept. Paired rows keep the choice they have.

**A describer** tells what there is to compare in a class the package can't read itself. This one is for a `Money` class with the methods `amount()` and `currency()`. Set it in `describers`, as `[MoneyDescriber::class]`:

```php
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\Describer;

final class MoneyDescriber implements Describer
{
    public function supports(object|string $subject): bool
    {
        return is_a($subject, Money::class, true);
    }

    public function shape(string $class): Shape
    {
        return new Shape($class, [
            new Field('amount', FieldType::Decimal, nullable: false),
            new Field('currency', FieldType::Text, nullable: false),
        ]);
    }

    public function snapshot(object $subject): Snapshot
    {
        return new Snapshot($this->shape($subject::class), [
            'amount' => $subject->amount(),
            'currency' => $subject->currency(),
        ]);
    }
}
```

- `snapshot()` gives a value for every field of the shape. One it leaves out counts as null.
- A nested record (`FieldType::Record`) is a `Snapshot`, and a list of records (`FieldType::RecordList`) is a list of them. Their `Field` has a `shape:`, and the shape of a list item names its `key:`.
- To merge as well, implement `IonDonos\Reconcile\Describers\Rebuilds`, whose `rebuild()` gets the plan and returns the merged object.
- It is asked for the objects you compare, not for objects inside them.

## What stops a merge

The preview is blocked (`isBlocked()`), and `apply()` throws `MergeBlocked`, when:

- **A link nobody named.** Another table has a foreign key to this one, and rows point at the other record. The merge lists them. Name the relation, or leave them with `ignoreLink('notes', 'customer_id')`. A table without the connection's prefix goes in double quotes: `ignoreLink('"legacy_files"', 'vendor_id')`. A link with no rows is only a note.
- **A unique clash.** A row that moves would break a unique index of its table, or a value you take is held by a third record, or can't be cleared on the other record. Pair the relation on the index's other columns, leave the row, or change the pick. A live and a soft-deleted row clash as well, and pairing doesn't help there. A value you take from a unique column moves: it is cleared on the other record first, and the result lists it.
- **A delete takes more along.** A foreign key would delete or empty rows that still point at the other record (with `Retire::Delete`) or at a paired row you delete, or it refuses the delete. Pick `leave` for that paired row, or let those rows point at something else first. `ignoreLink()` doesn't help here. The same goes for a paired row whose model has a key that isn't unique (`delete_takes_others`): Eloquent deletes by that key alone, so every row with it would go. The preview misses one case: with `Retire::Delete`, a row that points at the other record only once it has moved, through another unique column than the key. `apply()` then stops with `CannotMerge`, or with a `QueryException` when the foreign key refuses the delete, and everything rolls back.
- **The kept has-one row is soft-deleted** and the other record's is live (`kept_row_trashed`). Restore or remove the kept one first. A has-one or morph-one with more than one row for a record, soft-deleted rows included, can't be read at all: `diff()` and `merge()` throw `CannotDescribe`. Remove the extra rows, or name a has-many over the same table instead.
- **Two relations disagree** about a row: one deletes it while another keeps or moves it. Give the row the same pick in both, or name only one relation. When the kept record holds the row, only `leave` helps.
- **A record would point at itself**, such as a parent merged into its child. Keep that field, or leave that row. A longer loop in a tree isn't checked.

These throw a different error and write nothing:

- The records are the same, of different classes or connections, the other is already retired, or the model has no soft deletes and no `retire()` (`CannotMerge`).
- The plan is stale (`StaleMerge`).
- A pick is not allowed (`InvalidPick`): a pick inside a paired related row, or a choice that doesn't fit the change.
- A column can't be written safely (`CannotMerge`). A name with a dot, an arrow or ` as `, or a number such as `2024`, would make Laravel write to another column. When only the other record fills such a column, the default pick takes it and `Reconcile::merge()` itself throws, so a later `pick()` is too late. Use `ignore('old.phone')` or another pick policy.

Every exception extends `IonDonos\Reconcile\Exceptions\ReconcileException`. The package catches none of its own.

## Limits

Read these before the first merge on real data.

**Bulk moves skip model events.** Related rows move with one `UPDATE` per relation, so the moved models fire no events (`updated_at` is still touched). Observers and audit logs don't see them. Where you need them, use `->relation('orders', rowByRow: true)`: it saves row by row and is slower. If a listener cancels a save, the merge stops with `CannotMerge` and rolls back.

**Links without a foreign key are invisible.** The package finds links by the foreign keys in the database. A polymorphic link has none, and neither has a plain `customer_id` column without a constraint. Unless you name the relation, such rows aren't moved, aren't listed and don't stop the merge: they keep pointing at the retired record, also when it is deleted. The same goes for such links to a paired row you delete.

**What isn't compared isn't shown.** `$hidden` attributes, columns you `ignore()` and pivot columns that aren't in `withPivot()` never show in the preview. Their values stay with the other record or its pivot row, and are gone when that is deleted.

**Fields are picked one by one.** Taking `price` doesn't take its `currency`, and a `default_address_id` you take can point at an address that stays with the other record.

**Some columns can't be compared.** Text that isn't valid UTF-8 and PostgreSQL binary columns need `ignore()`.

**Filtered relations are refused.** Name `orders`, not `paidOrders`. The merge moves every row that holds the key, soft-deleted and globally scoped rows included, and a row left out of a filtered relation would still point at the retired record. A merge also refuses relations that don't link on the primary key or live on another connection.

**Release 1 doesn't write inside related rows.** A tag both records have shows its differing pivot values in the preview, but a pick to take them throws `InvalidPick`. Paired rows are left or deleted, as the relation says.

**The preview can't see everything.** It doesn't check unique indexes on an expression, on generated columns, or with PostgreSQL `INCLUDE` columns, and it reads a partial unique index as a full one (switch a wrong check off with `ignoreUnique('index_name')`). When such an index is hit, the database refuses the write and the whole merge rolls back. A saving event can also change a value that is taken: the result shows what ended up stored.

**Other writers.** `apply()` locks both records, the rows of every named relation and the rows its checks count. On MySQL, without an index on the link column, that can lock much more of the table. A row that another process adds to the other record during the merge can land on the retired record afterwards. On PostgreSQL, don't call `apply()` inside a `REPEATABLE READ` transaction (not the default): a late row can be left behind unseen.

**Databases.** The test suite runs on SQLite, and merges were checked by hand on MySQL 8.0 and PostgreSQL 17. Others aren't tested. On a MySQL server with many databases a preview is slow, because the foreign keys of all of them are read. A model on a runtime connection (`on()`, `setConnection()`) needs the same tables on its class's own connection. On MySQL, a paired row that points at itself through a foreign key with `restrict` or `no action` can't be deleted: the preview doesn't say so, `apply()` throws a `QueryException` and everything rolls back. PostgreSQL partitions each show up as an unknown link: `ignoreLink` works, except with `Retire::Delete`. When a partitioned table points at a paired row you delete, the merge stops, also when it deletes the rows in that table itself: pick `leave` for the paired row.

**Results hold data.** `MergeResult` and the `RecordsMerged` event carry field values, so take care when logging them. The event's models carry every column, also ones MySQL marks invisible, unless the model hides them. The event fires after the commit: if a listener throws, `apply()` throws, but the merge is done. The result lists rows by primary key, and pivot rows by the related key. The preview lists them by what they pair on.

## Releases to come

This is release 1: the diff, and the model merge with its preview. Next:

- **1.1:** the `spatie/laravel-data` describer.
- **2:** a change log, built on the diff.
- **3:** MCP tools, on `laravel/mcp`.
- **4:** a UI to pick values and see conflicts.

## Licence

MIT. See [LICENSE.md](LICENSE.md).
