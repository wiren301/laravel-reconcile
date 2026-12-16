# Merging models

This guide starts where [Your first merge](../README.md#your-first-merge) ends. It uses the same two customers: you keep customer 1 (the **kept record**) and merge customer 2 (the **other record**) into it.

- [Name the relations](#name-the-relations)
- [Rows that both records have](#rows-that-both-records-have)
- [Deeper levels](#deeper-levels)
- [Choose what the kept record takes](#choose-what-the-kept-record-takes)
- [What happens to the other record](#what-happens-to-the-other-record)
- [Leave columns out](#leave-columns-out)
- [Let a user decide on a page](#let-a-user-decide-on-a-page)
- [After the merge](#after-the-merge)

## Name the relations

Only the relations you name are merged:

```php
public function reconcile(Reconciliation $settings): Reconciliation
{
    return $settings
        ->relation('orders')
        ->relation('addresses')
        ->relation('tags');
}
```

You can name these types: has-one, has-many, belongs-to-many, morph-one, morph-many, morph-to-many and morphed-by-many. Any other type throws `CannotDescribe`.

Rows move, they aren't copied. An order keeps its id and everything else; it only gets another `customer_id` (and a new `updated_at`). Rows that are soft-deleted, or hidden by a global scope, move too. For a belongs-to-many, the row in the pivot table moves with all its columns.

Name the whole relation, such as `orders`. A filtered one, such as `paidOrders`, throws `CannotDescribe`, because the unpaid orders would stay behind.

### Polymorphic relations

These work the same way. Say customers have comments:

```php
public function comments(): MorphMany
{
    return $this->morphMany(Comment::class, 'commentable');
}
```

Then `->relation('comments')` is all you need. Don't forget it, because the package can't warn you about this kind of relation: a polymorphic relation has no foreign key in the database.

To find the ones you have, search your models for `morphOne`, `morphMany` and `morphToMany`.

## Rows that both records have

Suppose both customers have the tag `vip`. Moving it would give customer 1 the same tag twice. So the two rows form a **pair**, and a pair doesn't move:

- Customer 1 keeps its own row.
- The row of customer 2 stays on customer 2, also after customer 2 is soft-deleted.

The preview lists it under `staying`, with the key of the tag:

```php
$preview->staying['tags']; // [['key' => '1', 'reason' => 'paired']]
```

Usually you can leave that row there. To delete it instead:

```php
use IonDonos\Reconcile\Eloquent\Shared;

$settings->relation('tags', shared: Shared::Delete);
```

If the model of that row uses `SoftDeletes`, the row is soft-deleted.

### When are two rows a pair?

- **Tags and other belongs-to-many relations:** when they point at the same tag.
- **Has-one:** when both records have a row.
- **Has-many:** never, unless you say what makes two rows the same. Each address has its own id, so by default both addresses end up on customer 1.

Use `pairOn` to say that two addresses in the same street are one address:

```php
$settings->relation('addresses', pairOn: ['street']);
```

Two things to know about `pairOn`:

- If one customer has two addresses in the same street, it isn't clear which one belongs to the pair. Then `DuplicateKey` is thrown. Add more columns, such as `pairOn: ['street', 'number']`.
- A soft-deleted row and a live row are never a pair.

### When the two rows differ

Say both customers have the tag `vip`, but with another `role` in the pivot table. The preview shows the difference in `$preview->paired`. The value of customer 1 stays. Taking the value of customer 2 isn't possible in release 1, and trying it throws `InvalidPick`.

Pivot columns are only compared when the relation lists them with `withPivot('role')`.

## Deeper levels

An order has lines, and a line has serial numbers. Do you have to name those too? No. You only name the relations of the model you merge. What is below an order comes along with it:

```text
customer 2
└── order 2            moves to customer 1
    └── line 5         still points at order 2
        └── serial 6   still points at line 5
```

Only order 2 is changed. The rest still hangs under it, so it all belongs to customer 1 now.

### A row that stays keeps everything below it

This happens with a pair, and with a row you choose to leave. Say both customers have the address Main 1, and three deliveries point at the address of customer 2. That address stays on customer 2, so its deliveries stay there too.

The merge isn't blocked, but the preview has a note about it:

```php
foreach ($preview->notes as $note) {
    echo $note->detail;
}
```

```text
Also staying behind: 3 in deliveries, soft-deleted ones included. They point through address_id at rows of the
relation addresses that stay on App\Models\Customer 2 (row 2 of addresses). To bring them along, let those rows
move, or merge each pair first.
```

The note counts the rows directly below. What is below those stays behind as well. As always, the package only finds links with a foreign key.

### Merge from the bottom up

To bring the deliveries along, merge the two addresses first, and then the two customers:

```php
DB::transaction(function () use ($address1, $address2, $customer1, $customer2) {
    Reconcile::merge($address1, $address2)->apply();   // the deliveries move to address 1
    Reconcile::merge($customer1, $customer2)->apply();
});
```

`Address` needs its own setup for this, just like `Customer`:

```php
class Address extends Model
{
    use Reconcilable;

    public function reconcile(Reconciliation $settings): Reconciliation
    {
        return $settings
            ->relation('deliveries')
            ->retire(Retire::Delete); // address 2 is empty now, so it can go
    }

    // ...
}
```

## Choose what the kept record takes

Without any choices from you, this happens:

- A field of the kept record is filled in when it's empty. Otherwise it stays.
- Rows that only the other record has move to the kept record.

`picks()` shows every choice in the plan. The name on the left is the **path** of a difference. `name` is a field, and `orders[2]` is the order with id 2:

```php
$merge->picks();
// [
//   'name' => 'keep',
//   'phone' => 'take',
//   'orders[1]' => 'keep',
//   'orders[2]' => 'take',
//   'orders[3]' => 'take',
// ]
```

Change one choice with `pick()`, or several with `withPicks()`:

```php
$merge = $merge->pick('orders[3]', Choice::Leave);

$merge = $merge->withPicks(['name' => 'take', 'orders[3]' => 'leave']);
```

| What differs | What you can choose |
|---|---|
| A field | `keep` the kept record's value, or `take` the other one |
| A row that only the other record has | `take` it, or `leave` it on the other record |
| A has-one row that only the other record has | `take` it, or `keep` customer 1 without one (a has-one is treated like a field, so here it's `keep` and not `leave`) |
| A row that both records have | `leave` the other record's row, or `delete` it |
| A row that only the kept record has | Nothing to choose, it's always `keep` |

Any other choice throws `InvalidPick`.

To decide with code, use `pickUsing()`. This takes everything from the other record:

```php
$merge = $merge->pickUsing(fn (Change $change) => Choice::Take);
```

It asks only about differences where you have something to choose, and it doesn't ask about pairs. `Change` and `Choice` are in `IonDonos\Reconcile\Core`.

Want other choices by default, for every merge? See [Change the default choices](extending.md#change-the-default-choices).

Not sure about a path? Look it up in `picks()`. With `pairOn: ['street']` an address goes by its street instead of its id, as in `addresses[Main 1]`. And when it's soft-deleted, the path is `addresses:trashed[Main 1]`.

## What happens to the other record

After the merge the other record is no longer needed. The docs and the code call this **retiring** it. You have three options:

| Option | What happens |
|---|---|
| Soft delete | The default when the model uses `SoftDeletes`. |
| `->retire(Retire::Mark, 'merged_into_id')` | The row stays, and the id of the kept record is written in `merged_into_id`. The column must exist. |
| `->retire(Retire::Delete)` | The row is deleted for good. |

```php
use IonDonos\Reconcile\Eloquent\Retire;

return $settings
    ->relation('orders')
    ->retire(Retire::Mark, 'merged_into_id');
```

A model without soft deletes has to choose `Mark` or `Delete`. Otherwise `merge()` throws `CannotMerge`. There is no default for it, because a deleted row can't be brought back.

`Retire::Delete` only works when no rows still point at the other record. Pairs stay there, so delete them with `shared: Shared::Delete`. That isn't enough when they are only soft-deleted, because then the row still exists. Use a soft delete or `Retire::Mark` in that case.

## Leave columns out

```php
$settings->ignore('notes', 'last_login_at');
```

An ignored column isn't compared and isn't taken.

These are always left out: the primary key, the timestamps, the soft-delete column, columns the database calculates, and everything in the model's `$hidden`. You can bring back a hidden column with `include('api_token')`, but not the others.

## Let a user decide on a page

Often a person should look at the preview before the merge happens. A plan can be stored as an array, and used again in a later request:

```php
use IonDonos\Reconcile\Eloquent\ModelMerge;

// First request: show the preview and remember the plan
session(['merge' => $merge->toArray()]);

// Next request: add the user's choices and merge
$merge = ModelMerge::fromArray(session('merge'))->withPicks(['name' => 'take']);
$result = $merge->apply();
```

**What if the data changes in between?** Then the user would approve something they never saw. So both `fromArray()` and `apply()` check the records again. If a compared field changed, or a related row was added or removed, they throw `StaleMerge` and save nothing. Make a new plan and show it again.

**Keep the array on the server**, as in the example, or sign it. It says which two records to merge, and the package doesn't check who sent it or whether that user is allowed to merge them. That check is yours.

## After the merge

`apply()` reads both records from the database again. Changes you made to `$customer1` or `$customer2` but didn't save are not part of the merge. The two variables aren't updated either, so call `refresh()` on them.

`apply()` opens its own transaction, so you don't have to. You can also call it inside your own transaction, or in a queued job.

There is no undo. The result tells you what happened. Do you want to look it up later? Store it, or let [the change log](change-log.md#merges) do that for you.

| Property | What it holds |
|---|---|
| `fieldsWritten` | Each field that changed, with its value `from` and `to` |
| `moved` | The rows that moved, per relation |
| `leftBehind` | The rows that stayed on the other record, and why: `paired` or `picked` (you chose it) |
| `deleted` | The paired rows that were deleted |
| `uniqueValuesMoved` | Values from a unique column, which had to be cleared on the other record first |
| `keptKey`, `retiredKey` | The ids of the two records |
| `retired` | How the other record was retired |

The event `IonDonos\Reconcile\Eloquent\RecordsMerged` fires after everything is saved. If you call `apply()` inside your own transaction, it waits for that one too. It has the same result, and both records:

```php
use IonDonos\Reconcile\Eloquent\RecordsMerged;

Event::listen(function (RecordsMerged $event) {
    $event->kept;
    $event->retired;
    $event->result;
});
```

Be careful when you log the result or the event: they hold real customer data.

The preview and the result can name the same row differently. With `pairOn: ['street']` the preview shows an address as `Main 1`, and the result shows its id.
