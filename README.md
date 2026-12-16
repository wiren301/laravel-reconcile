# Laravel Reconcile

The same customer is in your database twice. This package merges the two records into one. Orders and other related rows move along, and you see what will happen before anything is saved.

It can also show you what differs between any two records or objects, and keep a log of every change to your models.

## Example

Jan is in the database twice:

| | Customer 1 | Customer 2 |
|---|---|---|
| name | Jan | Jan de Vries |
| phone | *empty* | 06 12345678 |
| orders | 1 | 2 and 3 |

You keep customer 1 and merge customer 2 into it:

```php
Reconcile::merge($customer1, $customer2)->apply();
```

Now the database looks like this:

| | Customer 1 | Customer 2 |
|---|---|---|
| name | Jan | Jan de Vries |
| phone | **06 12345678** | 06 12345678 |
| orders | **1, 2 and 3** | *none* |
| | | **soft-deleted** |

- **The phone number was filled in**, because customer 1 had none.
- **The name stayed**, because customer 1 already had one. You can choose the other name instead.
- **The orders moved** to customer 1.
- **Customer 2 was soft-deleted**, because the model uses `SoftDeletes`. You can still look it up.

The package doesn't search for duplicates. You tell it which two records are the same.

## Install

You need PHP 8.3 or higher, and Laravel 12 or 13.

```bash
composer require iondonos/laravel-reconcile
```

## Your first merge

### 1. Prepare the model

Add the `Reconcilable` trait, and name the relations whose rows should move:

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;

class Customer extends Model
{
    use Reconcilable;
    use SoftDeletes;

    public function reconcile(Reconciliation $settings): Reconciliation
    {
        return $settings->relation('orders');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
```

Does your model have no soft deletes? Then [say what should happen to the other record](docs/merging-models.md#what-happens-to-the-other-record).

### 2. Look before you merge

`merge()` saves nothing. It gives you a plan, and `preview()` shows what that plan would do:

```php
use IonDonos\Reconcile\Facades\Reconcile;

$merge = Reconcile::merge($customer1, $customer2); // keep the first, merge the second into it

$preview = $merge->preview();

$preview->fieldChoices; // ['name' => 'keep', 'phone' => 'take']
$preview->moving;       // ['orders' => ['2', '3']]
$preview->isBlocked();  // false: nothing stops this merge
```

`keep` means customer 1 keeps its own value. `take` means it takes the value of customer 2.

### 3. Change what you don't agree with

```php
use IonDonos\Reconcile\Core\Choice;

$merge = $merge->pick('name', Choice::Take);
```

`pick()` doesn't change the plan you have. It returns a new one, so store it.

### 4. Merge

```php
$result = $merge->apply();

$result->fieldsWritten; // name and phone, each with its old and new value
$result->moved;         // ['orders' => ['2', '3']]
```

Everything is saved in one transaction: if a step fails, nothing is saved. Your `$customer1` variable still holds the old values, so call `$customer1->refresh()` before you use it again.

## When a merge is blocked

Suppose customer 2 also has an address, and you didn't name the `addresses` relation. The package doesn't guess what should happen to that address. It blocks the merge and tells you why:

```php
foreach ($preview->conflicts as $conflict) {
    echo $conflict->detail;
}
```

```text
Rows in addresses that point at App\Models\Customer 2 through customer_id: 1. No named relation covers them.
Name the relation, or leave them with ignoreLink('addresses', 'customer_id').
```

If you call `apply()` anyway, it throws `MergeBlocked` and saves nothing. [When a merge is blocked](docs/blocked-merges.md) lists every reason and what to do about it.

Also look at `$preview->notes`. Notes don't block the merge, but they can tell you that some rows stay behind.

## Only see the differences

`diff()` compares two records, or two objects of the same class. It never saves anything:

```php
Reconcile::diff($customer1, $customer2)->toArray();
// [
//   ['path' => 'name', 'kind' => 'changed', 'old' => 'Jan', 'new' => 'Jan de Vries'],
//   ['path' => 'phone', 'kind' => 'changed', 'old' => null, 'new' => '06 12345678'],
//   ['path' => 'orders[1]', 'kind' => 'removed', 'old' => ['id' => 1], 'new' => null],
//   ['path' => 'orders[2]', 'kind' => 'added', 'old' => null, 'new' => ['id' => 2]],
//   ['path' => 'orders[3]', 'kind' => 'added', 'old' => null, 'new' => ['id' => 3]],
// ]
```

It also works on plain PHP objects, without a model or a database: see [Comparing objects](docs/comparing-objects.md). Objects of `spatie/laravel-data` [work too](docs/laravel-data.md).

## See what changed, and who did it

Add the `LogsChanges` trait to a model. From then on, every change you save is written to a log:

```php
$customer->update(['phone' => '06 999']);

$customer->history()->first()->toArray();
// [
//   'event' => 'updated',
//   'at' => '2026-12-16T14:05:00+00:00',
//   'by' => ['type' => 'App\Models\User', 'id' => 7],
//   'changes' => [['path' => 'phone', 'kind' => 'changed', 'old' => '06 12345678', 'new' => '06 999']],
//   'merge' => null,
// ]
```

A merge is logged too, on both customers. The log needs one more step to install: see [The change log](docs/change-log.md).

## Before you merge real data

Four things to know first:

1. **There is no undo.** Customer 2 may only be soft-deleted, but its orders have moved. Store `$result` or use [the change log](docs/change-log.md#merges) if you want to know later what changed, and make a backup before your first real merge.
2. **Some links are invisible to the package.** It warns you about a forgotten table only when that table has a real foreign key, made with `constrained()` or `foreign()`. Polymorphic relations, such as comments, never have one. If you don't name such a relation, its rows stay on customer 2 and you get no warning.
3. **Your observers don't see the rows that move.** Orders move in bulk, without `updating` or `saved` events. Do you need those events? Use `->relation('orders', rowByRow: true)`. The events of the two customers themselves do fire.
4. **Fields you hide or ignore don't show in the preview.** That includes everything in the model's `$hidden`.

The rest is in [Limits](docs/limits.md).

## Guides

| I want to… | Read |
|---|---|
| merge more relations or deeper levels, or let a user decide on a page | [Merging models](docs/merging-models.md) |
| find out why a merge is blocked | [When a merge is blocked](docs/blocked-merges.md) |
| log every change to a model | [The change log](docs/change-log.md) |
| compare or merge plain PHP objects | [Comparing objects](docs/comparing-objects.md) |
| compare or merge objects of laravel-data | [Objects of laravel-data](docs/laravel-data.md) |
| know when two values count as the same | [When two values are the same](docs/same-values.md) |
| add my own rules, or change the default choices | [Extending](docs/extending.md) |
| know what it can't do | [Limits](docs/limits.md) |

## What's next

Planned, in this order:

- MCP tools, so an AI assistant can use it
- a page to compare two records and choose the values

## Licence

MIT. See [LICENSE.md](LICENSE.md).
