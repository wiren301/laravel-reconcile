# Laravel Reconcile

Find what differs between two records by one set of rules, and merge duplicate Eloquent models with their related rows.

## What it does

- **Diff.** Give it two objects of the same class and it lists what differs. Every type has one rule for "the same": `42` and `"42"` are never a change, and `' Jan@X.nl'` and `'jan@x.nl'` are not one once you add the `IgnoreCase` rule.
- **Merge models.** Two customers turn out to be one person. You keep one, and the package moves the orders, tags and other related rows of the other onto it. Then it retires the other.
- **Preview first.** Before it writes, it tells you what moves, what stays and what stops the merge. Nothing is dropped without being listed.
- **Plain classes too.** Readonly data classes get the same diff and merge, with no model and no database.

It does not find duplicates (you say which two records are one), and it does not clean data: rules decide what counts as a change, and a merge writes values as they are stored.

Needs PHP 8.3 and Laravel 12 or 13.

## Install

```bash
composer require iondonos/laravel-reconcile
```

The config file is optional:

```bash
php artisan vendor:publish --tag=laravel-reconcile-config
```

It holds three settings: `describers` (your own describer classes, checked first), `type_defaults` (switch off the default rule of a type) and `default_pick` (the class that decides what a merge takes, `FillBlanks` by default).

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

Merge `$other` into `$keep`:

```php
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Facades\Reconcile;

$merge = Reconcile::merge($keep, $other);

$preview = $merge->preview();
$preview->isBlocked(); // false
$preview->moving;      // ['orders' => ['2', '3'], 'tags' => ['2']]
$preview->staying;     // ['orders' => [], 'tags' => [['key' => '1', 'reason' => 'paired']]]

$merge->picks();       // ['name' => 'keep', 'phone' => 'take', ...]
$merge = $merge->pick('name', Choice::Take); // returns a new plan

$result = $merge->apply();
$result->moved;        // ['orders' => ['2', '3'], 'tags' => ['2']]
$result->retired;      // Retire::SoftDelete
```

What happened:

- By default a field takes the other record's value only when the kept one is empty and the other is not. `phone` was empty on the kept record, so it was taken. `name` differed, so the kept one stayed until you picked `Take`.
- Related rows that only the other record has moved to the kept record, with one `UPDATE` per relation. They are not recreated, and pivot columns go along.
- Tag 1 is on both records, so it is paired. It stays on the other record, and its differing `role` shows in the preview. To delete paired rows instead, use `relation('tags', shared: Shared::Delete)`. That also deletes what hangs under them by a database cascade.
- The other record was soft-deleted. A model without soft deletes must say how to retire it: `->retire(Retire::Mark, 'merged_into_id')` writes the kept key into that column, `->retire(Retire::Delete)` deletes the row. There is no default, because deleting can't be undone.
- Both records are read again inside the transaction. Unsaved changes on `$keep` and `$other` are not part of the merge, and those instances stay as they were: refresh them after `apply()`.

Picks are a path and a choice (`keep`, `take`, `leave`, `delete`), so a plan can go to a page and come back:

```php
use IonDonos\Reconcile\Eloquent\ModelMerge;

$data = $merge->toArray();                    // class, keys, fingerprint, picks
$result = ModelMerge::fromArray($data)->apply();
```

`fromArray()` reads both records again. If either of them, or the keys of their related rows, changed since the plan was made, `apply()` throws `StaleMerge` and writes nothing. The array is trusted input: keep it on the server or sign it. The fingerprint shows that data is stale, not who sent it. Your code decides who may merge what.

A model without `reconcile()` still works: its own fields are compared and no related rows move. `Reconciliation` also has `ignore()` and `include()` for columns (the key, timestamps, soft-delete column and `$hidden` attributes are left out by default), and `relation('addresses', pairOn: ['line_1'])` to pair has-many rows on columns, instead of treating each as new.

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

A class it can't describe (`mixed`, a union other than `?T`, an array without a list doc, a pure enum) throws `CannotDescribe` with the class and the property. It never guesses.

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

Rules you add to a field:

- `IgnoreCase`: `Jan@X.nl` equals `jan@x.nl`.
- `Phone('NL')`: numbers are compared in E.164 form, for a default region. Needs `composer require giggsey/libphonenumber-for-php`, otherwise `MissingPackage` is thrown.
- Your own: a class that implements `IonDonos\Reconcile\Core\Rule` (one method, `normalize($value)`). On a model, pass it to `->rule('column', new YourRule)`.

Rules run in the order you give them.

## What stops a merge

The preview is blocked (`isBlocked()`), and `apply()` throws `MergeBlocked`, when:

- **A link nobody named.** Another table has a foreign key to this one, and rows point at the other record. The merge lists them. Name the relation, or leave them with `ignoreLink('notes', 'customer_id')`. A table without the connection's prefix goes in double quotes: `ignoreLink('"legacy_files"', 'vendor_id')`. A link with no rows is only a note.
- **A unique clash.** A row that moves would break a unique index of its table, or a value you take is held by a third record, or can't be cleared on the other record. Pair the relation on the index's other columns, leave the row, or change the pick. A value you take from a unique column moves: it is cleared on the other record first, and the result lists it.
- **Deleting the other record hurts.** With `Retire::Delete`, rows that a foreign key would cascade-delete, nullify or block are listed.
- **Two relations disagree** about a row: one deletes it while another keeps or moves it, also when the kept record holds it. Give the row the same pick in both, or name only one relation.

These throw a different error and write nothing:

- The records are the same, of different classes or connections, or the other is already retired (`CannotMerge`).
- The plan is stale (`StaleMerge`).
- A pick is not allowed (`InvalidPick`): a pick inside a paired related row, or a choice that doesn't fit the change.
- The model has no way to retire the other record (`CannotMerge`): add soft deletes or call `retire()`.
- A column can't be written safely (`CannotMerge`). A name with a dot, an arrow or ` as `, or a number such as `2024`, would make Laravel write to another column. When only the other record fills such a column, the default pick takes it and `Reconcile::merge()` itself throws, so a later `pick()` is too late. Use `ignore('old.phone')` or another pick policy.

Every exception extends `IonDonos\Reconcile\Exceptions\ReconcileException`. The package catches none of its own.

## Limits

Read these before the first merge on real data.

**Bulk moves skip model events.** Related rows move with one `UPDATE` per relation, so the moved models fire no events (`updated_at` is still touched). Observers and audit logs don't see them. Where you need them, use `->relation('orders', rowByRow: true)`: it saves row by row and is slower. If a listener cancels a save, the merge stops with `CannotMerge` and rolls back.

**Name polymorphic links.** A morph link has no foreign key, so the package can't see it: it moves only the morph relations you name. With `Retire::Delete`, morph rows that you picked to stay point at a record that is gone.

**Filtered relations are refused.** Name `orders`, not `paidOrders`. The merge moves every row that holds the key, soft-deleted and globally scoped rows included, and a row left out of a filtered relation would still point at the retired record. Relations that don't link on the primary key, or live on another connection, are refused too.

**Release 1 doesn't write inside related rows.** A tag both records have shows its differing pivot values in the preview, but a pick to take them throws `InvalidPick`. Paired rows are left or deleted, as the relation says.

**The preview can't see everything.** It doesn't check unique indexes on an expression, on generated columns, or with PostgreSQL `INCLUDE` columns, and it reads a partial unique index as a full one (switch a wrong check off with `ignoreUnique('index_name')`). When such an index is hit, the database refuses the write and the whole merge rolls back. A saving event can also change a value that is taken: the result shows what ended up stored.

**Other writers.** `apply()` locks both records, the rows of every named relation and the rows its checks count. On MySQL, without an index on the link column, that can lock much more of the table. A row that another process adds to the other record during the merge can land on the retired record afterwards. On PostgreSQL, don't call `apply()` inside a `REPEATABLE READ` transaction (not the default): a late row can be left behind unseen.

**Databases.** A model on a runtime connection (`on()`, `setConnection()`) needs the same tables on its class's own connection. PostgreSQL partitions each show up as an unknown link: `ignoreLink` works, except with `Retire::Delete`.

**Results hold data.** `MergeResult` and the `RecordsMerged` event carry field values, so take care when logging them. The event's models carry every column, also ones MySQL marks invisible, unless the model hides them. The event fires after the commit: if a listener throws, `apply()` throws, but the merge is done. The result lists rows by primary key, and pivot rows by the related key. The preview lists them by what they pair on.

## Releases to come

This is release 1: the diff, and the model merge with its preview. Next:

- **1.1:** the `spatie/laravel-data` describer.
- **2:** a change log, built on the diff.
- **3:** MCP tools, on `laravel/mcp`.
- **4:** a UI to pick values and see conflicts.

## Licence

MIT. See [LICENSE.md](LICENSE.md).
