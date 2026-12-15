# When a merge is blocked

A merge is blocked when going on would lose data, break a rule of your database, or leave rows behind without anyone knowing. Nothing is saved until you solve it.

Ask the preview for the reasons:

```php
$preview = $merge->preview();

if ($preview->isBlocked()) {
    foreach ($preview->conflicts as $conflict) {
        $conflict->kind->value; // 'unknown_link'
        $conflict->detail;      // the reason in one or two sentences
    }
}
```

Find the `kind` below. As in the other guides, customer 1 is the kept record and customer 2 the other record.

| Kind | In short |
|---|---|
| [`unknown_link`](#unknown_link) | A table you didn't mention points at customer 2 |
| [`unique_clash`](#unique_clash) | Two rows would get the same unique value |
| [`unique_value_held_elsewhere`, `unique_value_cannot_clear`, `unique_value_referenced`](#unique_value_held_elsewhere-unique_value_cannot_clear-unique_value_referenced) | A unique value can't go to customer 1 |
| [`delete_cascades`, `delete_nullifies`, `delete_blocked`](#delete_cascades-delete_nullifies-delete_blocked) | Deleting a row would affect other rows |
| [`delete_takes_others`](#delete_takes_others) | Deleting one row would delete more than that row |
| [`kept_row_trashed`](#kept_row_trashed) | The row customer 1 would keep is soft-deleted |
| [`relations_disagree`](#relations_disagree) | Two relations want something else with the same row |
| [`self_link`](#self_link) | A record would point at itself |

## unknown_link

**What's wrong.** Another table has a foreign key to customers, and some of its rows point at customer 2. You didn't name a relation for it, so the package doesn't know what to do with them.

**What to do.** Name the relation, and the rows move:

```php
$settings->relation('addresses');
```

Or say that they may stay on customer 2:

```php
$settings->ignoreLink('addresses', 'customer_id');
```

Copy the table name from the message. Sometimes it's in double quotes, and then those belong to it: `ignoreLink('"legacy_files"', 'customer_id')`.

If no rows point at customer 2, the merge isn't blocked. You only get a [note](#notes-dont-block-a-merge).

## unique_clash

**What's wrong.** A row that moves would get the same unique value as a row customer 1 already has. For example: a customer can have one address per `type`, and both customers have a `home` address.

**What to do.** Choose one:

- Treat the two rows as [a pair](merging-models.md#rows-that-both-records-have): `->relation('addresses', pairOn: ['type'])`.
- Leave the row on customer 2: `->pick('addresses[7]', Choice::Leave)`.

Is one of the two rows soft-deleted? Then `pairOn` doesn't help, because a live and a soft-deleted row are never a pair. Leave the row on customer 2.

## unique_value_held_elsewhere, unique_value_cannot_clear, unique_value_referenced

**What's wrong.** You take a value from a unique column, such as `email`. Two customers can't have the same email, so it's cleared on customer 2 before customer 1 gets it. That isn't possible when:

- the column can't be empty (`unique_value_cannot_clear`),
- rows in another table point at customer 2 by that value, instead of by its id (`unique_value_referenced`),
- the index covers more columns, and a third customer already has the combination that customer 1 would get (`unique_value_held_elsewhere`).

**What to do.** Keep the value of customer 1:

```php
$merge = $merge->pick('email', Choice::Keep);
```

## delete_cascades, delete_nullifies, delete_blocked

**What's wrong.** The merge would delete a row that other rows still point at. Because of the foreign key, the database would:

- delete those other rows too (`delete_cascades`),
- empty their link (`delete_nullifies`),
- or refuse (`delete_blocked`).

**What to do** depends on which row would be deleted. The message names it.

**Customer 2 itself.** You use `Retire::Delete`, and some rows stay on customer 2: a pair, a row you chose to leave, or a table you left out with `ignoreLink()`. Choose one:

- Move those rows: pick `take` for them, or name the relation you ignored.
- If they are pairs, delete them: `->relation('tags', shared: Shared::Delete)`. This doesn't help when the model of those rows uses `SoftDeletes`, because a soft-deleted row still points at customer 2.
- Don't delete customer 2, but [retire it in another way](merging-models.md#what-happens-to-the-other-record).

**A paired row.** You use `Shared::Delete`, and something else points at that row. Choose one:

- Leave the row on customer 2: `->pick('addresses[Main 1]', Choice::Leave)`.
- First let the other rows point at something else.

## delete_takes_others

**What's wrong.** The merge would delete a paired row whose model has a key that isn't unique. Eloquent deletes by that key alone, so every row with the same key would go.

**What to do.** Leave that row with `Choice::Leave`, or give the model a key that is unique.

## kept_row_trashed

**What's wrong.** Both customers have a has-one row, such as a profile. The profile of customer 1 is soft-deleted and the one of customer 2 isn't. After the merge, customer 1 would have no working profile.

**What to do.** Restore the profile of customer 1, or remove it for good. Then make a new plan.

## relations_disagree

**What's wrong.** You named two relations that use the same table, and they want something else with the same row. One deletes it, and the other keeps or moves it.

**What to do.** Name only one of the two, or give the row the same choice in both. If the row belongs to customer 1, only `leave` helps.

## self_link

**What's wrong.** A record would point at itself. For example: one customer is the parent company of the other, and you merge the two.

**What to do.** Keep the field (`->pick('parent_id', Choice::Keep)`), or leave the row that would point at itself. The message says which of the two.

Only a record that points at itself is found. A longer circle isn't, such as A under B and B under A.

## Notes don't block a merge

Some things are good to know but don't stop the merge. They are in `$preview->notes`. A note has the same properties as a conflict:

| Kind | What it tells you |
|---|---|
| `rows_below` | Some rows stay on customer 2, and other rows hang under those. They stay behind too. See [Deeper levels](merging-models.md#deeper-levels). |
| `empty_link` | A table you didn't name can point at a customer, but has no rows for customer 2. Nothing to do now. For another customer it can be an `unknown_link`. |

## Errors instead of a blocked preview

Some problems don't show in the preview. They throw an error, and nothing is saved:

| Error | Why |
|---|---|
| `MergeBlocked` | You called `apply()` while the preview was blocked. |
| `StaleMerge` | The data changed after you made the plan. Make a new one. |
| `InvalidPick` | That choice [isn't possible](merging-models.md#choose-what-the-kept-record-takes) for that difference, or the path doesn't exist. |
| `CannotMerge` | These two records can't be merged: they are the same record, are of different classes or on different databases, or one is already retired. Or the model has no soft deletes and [doesn't say what to do instead](merging-models.md#what-happens-to-the-other-record). |
| `CannotDescribe` | The package can't read the model or class. For example, a customer has two rows in a has-one or morph-one relation. Remove one, or name a has-many on the same table. |
| `DuplicateKey` | One record has two rows that are the same according to [`pairOn`](merging-models.md#when-are-two-rows-a-pair), or a list holds the same item twice. |
| `ClassMismatch` | You compare two objects of different classes. |
| `MissingPackage` | You use the `Phone` rule without [its package](same-values.md#extra-rules). |
| `InvalidConfiguration` | A setting in `config/reconcile.php` isn't right. |
| `UnreadableValue` | A stored value doesn't fit its type, such as text in a date column. |

All of them extend `IonDonos\Reconcile\Exceptions\ReconcileException`, so you can catch them together. Errors of the database itself, such as `QueryException`, come through as they are.

Two rare cases:

- **Column names with a dot, an arrow or ` as `, or that are only a number.** Laravel would write to another column, so `CannotMerge` is thrown. If only customer 2 has a value there, `merge()` itself throws, before you can make a choice. Use `ignore('old.phone')`.
- **Foreign keys on another column than the id.** Say a table points at `customers.code` instead of `customers.id`, and you use `Retire::Delete`. Then a row that moves can still point at customer 2, and the preview doesn't see that. `apply()` throws `CannotMerge` or `QueryException`, and nothing is saved.
