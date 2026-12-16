# Limits

What the package can't do, or does differently than you might expect. Read the first part before you merge real data. The rest matters only in special cases.

As in the other guides, customer 1 is the kept record and customer 2 the other record.

## Read this first

### There is no undo

When a merge is done, the package can't turn it back. A soft-deleted customer can be restored, but its orders have moved. The result of `apply()` lists every row that moved and every field that changed, with the old value. Store it if you may need it, or use [the change log](change-log.md#merges).

### Rows that move fire no model events

The rows of a relation move in bulk. Observers and logs on those models don't notice it, and that includes [our own change log](change-log.md). `updated_at` does change. The events of customer 1 and customer 2 themselves do fire.

Do you need the events? This saves the rows one by one, which is slower:

```php
$settings->relation('orders', rowByRow: true);
```

If a listener cancels one of those saves, the whole merge stops with `CannotMerge` and nothing is saved.

### Links without a foreign key are not found

The package finds the tables that point at customers by their foreign keys in the database. Two kinds of links have none:

- polymorphic relations, such as `commentable_id` with `commentable_type`,
- a `customer_id` column that was made without `constrained()` or `foreign()`.

Name those relations yourself. If you don't, their rows keep pointing at customer 2, even when customer 2 is deleted. The preview doesn't mention them.

It's the same when you delete a pair. Say you delete the second address, and another table has an `address_id` without a foreign key. Its rows then point at an address that no longer exists.

### Hidden and ignored values are not shown

These never show in the preview:

- attributes in the model's `$hidden`,
- columns you leave out with `ignore()`,
- pivot columns that aren't in `withPivot()`.

They stay on customer 2. If you delete customer 2 or its pivot row for good, they are gone.

Only the `$hidden` of the class counts. `makeHidden()` and `makeVisible()` on one record change nothing for a comparison, a merge or the log.

### Every field is chosen on its own

The package doesn't know that some fields belong together. If it takes `price`, it doesn't take `currency` along. And if it takes `default_address_id`, the address itself can still stay on customer 2.

Check such fields in the preview.

## Related rows

- **All rows are read into memory.** A plan reads every row of the relations you name, for both records. Keep that in mind for a relation with a very large number of rows.
- **You can't change values inside a row that both records have.** You see the difference in the preview, but you can only leave or delete the row of customer 2. Trying something else throws `InvalidPick`.
- **Pairs are not merged with each other.** If both customers have the same address, what hangs under the address of customer 2 stays there. The preview has a note about it. See [Deeper levels](merging-models.md#deeper-levels).
- **The relation must use the primary key of the model**, and its table must be on the same database connection. Otherwise the merge is refused.
- **A has-one or morph-one relation can have only one row per record**, and soft-deleted rows count too. With more rows, `diff()` and `merge()` throw `CannotDescribe`.

## Columns

- Text that isn't valid UTF-8 can't be compared, and neither can binary columns in PostgreSQL. Leave them out with `ignore()`.
- A listener on the `saving` event can change a value while it's saved. The result shows what was really stored.

## Unique indexes

The preview checks unique indexes, but not all of them:

- **Not checked:** indexes on an expression or on a column the database calculates, and PostgreSQL indexes with `INCLUDE`. If the merge breaks one, the database refuses it and nothing is saved.
- **Checked too strictly:** an index on only a part of the rows is treated as if it covers all rows. If that blocks a merge for no good reason, switch the check off with `ignoreUnique('index_name')`.

## When others change data at the same time

`apply()` locks both records, their related rows and the rows it checks, so most changes have to wait until the merge is done. Three things to know:

- **A new row can arrive too late.** If another process adds an order to customer 2 during the merge, that order can stay on customer 2.
- **On MySQL, put an index on the link column**, such as `customer_id`. Without one, MySQL can lock much more of the table.
- **On PostgreSQL, don't call `apply()` inside a `REPEATABLE READ` transaction.** Then a late row can stay behind without anyone noticing. PostgreSQL doesn't use this level unless you ask for it.

## Databases

The automatic tests run on SQLite. Merges were also checked by hand on MySQL 8.0 and PostgreSQL 17. Other databases weren't tested.

**MySQL**

- A preview is slow on a server with many databases, because MySQL reads the foreign keys of all of them.
- In the change log, the fields of one entry can come in another order than the columns of the table. MySQL sorts them its own way.
- A paired row that points at itself can't be deleted when its foreign key says `restrict` or `no action`. The preview doesn't show this. `apply()` throws a `QueryException` and nothing is saved.

**PostgreSQL with partitioned tables**

- Each partition shows up as its own unknown link. `ignoreLink()` solves that, but not with `Retire::Delete`.
- If a partitioned table points at a paired row that you delete, the merge stops. Choose `leave` for that row.

**More than one connection**

- If you set the connection while your app runs, with `on()` or `setConnection()`, the model's own connection needs the same tables.

## Results and events

- The result and the `RecordsMerged` event hold real values from your database. Be careful when you log them.
- The two models in the event hold every column, even ones that MySQL marks as invisible, unless the model hides them.
- The event fires after everything is saved. If your listener throws an error, `apply()` throws it too, but the merge is already done.

## The change log

**What isn't logged**

[The log](change-log.md) works with the events of a model. What skips those events, skips the log:

- `Customer::query()->update([...])`, `->delete()` on a query, and raw SQL,
- `saveQuietly()` and everything else that saves without events,
- `attach()`, `detach()` and `sync()`, because they change the pivot table and not the customer,
- rows that the database itself deletes or changes, for example with `cascadeOnDelete()`,
- rows that move in a merge without `rowByRow: true`.

A `created` entry has only the values you gave. A default that the database fills in isn't in there.

The columns of a table are read once per request or job. If you add a column and then save records in that same run, for example in one migration, the new column isn't logged yet.

**The entry and the save**

- Saving a record and writing its entry are two steps. If the second one fails, you get an error, but the record is saved already. Do they have to succeed together? Put the save in a `DB::transaction()`. A merge always does that.
- That only works when the log is in the same database as the model. With another connection, a save that's rolled back can leave an entry behind.
- Sometimes a value has to be read from the database, which costs one extra query: after `increment()`, `decrement()` or a save with `DB::raw()`, and when a listener saves the same record again.
- A model that uses the trait can't have its own `fireModelEvent()` method, because the trait needs that one. Move yours to a parent class.
- Does your login code save the user while it looks up who is logged in, for example to count visits? Then use `saveQuietly()` there. Otherwise logging that save looks up the user again, and so on.

**Which record an entry belongs to**

- An entry is found by the class and the key of the record. If you change the key, the history starts again.
- The same happens when you rename the class, or add it to the morph map later.
- The table needs a primary key of one column, and the model has to know it after saving. Otherwise you get an `InvalidConfiguration` error. For a pivot model with an `id`, set `$incrementing = true`.

**What others can read**

- `$visible` doesn't limit the log, only `$hidden` and `ignore()` do.
- The log holds real values from your database. See [Delete entries](change-log.md#delete-entries).
- With an activity model of your own for spatie's log, don't give its columns an encrypted cast. `history()` can't read those.
