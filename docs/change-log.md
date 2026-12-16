# The change log

Who changed this phone number, and when? Add one trait to a model, and every change you save is written down.

- [Example](#example)
- [Install](#install)
- [What is logged](#what-is-logged)
- [What is left out](#what-is-left-out)
- [Merges](#merges)
- [Who did it](#who-did-it)
- [Delete entries](#delete-entries)
- [Use your own log](#use-your-own-log)

## Example

Add the `LogsChanges` trait:

```php
use IonDonos\Reconcile\Eloquent\LogsChanges;

class Customer extends Model
{
    use LogsChanges;
}
```

Now save something, as you always do:

```php
$customer->update(['phone' => '06 12345678']);
```

`history()` gives you what happened to this customer, newest first:

```php
$customer->history()->first()->toArray();
// [
//   'event' => 'updated',
//   'at' => '2026-12-16T14:05:00+00:00',
//   'by' => ['type' => 'App\Models\User', 'id' => 7],
//   'changes' => [
//     ['path' => 'phone', 'kind' => 'changed', 'old' => null, 'new' => '06 12345678'],
//   ],
//   'merge' => null,
// ]
```

User 7 filled in the phone number, which was empty before.

`history(10)` gives the last ten entries. The trait also works without `Reconcilable`.

## Install

The package needs a place to keep the log. Choose one of these two.

### The log of spatie

This is the default. It uses [spatie/laravel-activitylog](https://spatie.be/docs/laravel-activitylog), version 4 (from 4.10.1) or 5:

```bash
composer require spatie/laravel-activitylog
php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider" --tag="activitylog-migrations"
php artisan migrate
```

Do you use that package already? Then there is nothing to install or set, as long as its table is up to date:

- **Version 4:** the table needs an `event` column. An old installation can miss it. The last two commands above add it.
- **Version 5:** the table needs an `attribute_changes` column. If you came from version 4, follow [spatie's upgrade guide](https://github.com/spatie/laravel-activitylog/blob/main/UPGRADING.md).

A few things to know:

- **Do your models have UUID or ULID keys?** Then change spatie's migration before you run it. The line with `subject` is for your models, and the line with `causer` is for your users. Use `nullableUuidMorphs` or `nullableUlidMorphs` there instead of `nullableMorphs`. If some models have numbers and others UUIDs, use our own table: that one takes every kind of key.
- The entries have the log name `reconcile`, so you can tell them apart from your own. `history()` shows only those.
- Don't use spatie's `LogsActivity` on the same model. Every change would be logged twice, so you get an `InvalidConfiguration` error.
- When you switch spatie's log off, nothing is logged here either.

### A table of this package

Don't want another package? Then use our own table, `reconcile_changes`:

```bash
php artisan vendor:publish --tag=reconcile-migrations
php artisan vendor:publish --tag=reconcile-config
php artisan migrate
```

Set it in `config/reconcile.php`:

```php
'change_log' => \IonDonos\Reconcile\Log\TableChangeLog::class,
```

`history()` gives the same entries with both. If you switch later, the old entries stay where they are, and `history()` doesn't show them anymore.

## What is logged

| Event | When | What is in `changes` |
|---|---|---|
| `created` | a new record is saved | every field that has a value |
| `updated` | a record is saved and something changed | only the fields that changed |
| `deleted` | a record is deleted, or soft-deleted | the last value of every field that had one |
| `restored` | a soft-deleted record comes back | nothing |
| `merged` | the record was part of a [merge](#merges) | the fields that the merge changed |

A change counts only when the two values are [not the same](same-values.md). If `' Jan '` becomes `'Jan'`, there is no entry. The rules you set in `reconcile()` count here too.

An entry is an object. `toArray()` is handy for a page or an API. In your code you can use its properties:

```php
$entry = $customer->history()->first();

$entry->event; // LogEvent::Updated
$entry->old;   // ['phone' => null]
$entry->new;   // ['phone' => '06 12345678']
$entry->at;    // a DateTimeImmutable
$entry->by;    // ['type' => 'App\Models\User', 'id' => 7]
```

Sometimes the old value isn't known. That happens when you load a record without a column, with `select()`, and then change that column. It also happens when you change a record right after `create()`, in a column you didn't give a value. The entry then has the new value and no `old`. In the same way, a record that you loaded with `select('id')` and then delete gives an entry without its last values.

### The history of a record that is gone

You don't need the record itself, only its key:

```php
$customer = (new Customer)->forceFill(['id' => 2]);

$customer->history()->first()->toArray(); // who deleted it, when, and its last values
```

## What is left out

These never get into the log:

- the primary key, `created_at`, `updated_at` and `deleted_at`,
- everything in the model's `$hidden`, unless you name it with `include()`,
- columns you leave out with `ignore()`,
- the remember token of a user.

Some values are logged in another form:

| Value | In the log |
|---|---|
| a column with an `encrypted` cast | the encrypted text, as it is in the database |
| a column with a `hashed` cast | `a hashed value`, so you see that it changed |
| an encrypted value that can't be decrypted | `a value that cannot be decrypted` |
| binary data | `binary data, 16 bytes` |

Laravel's own `User` model has `password` in `$hidden`. So a changed password gives no entry there, unless you use `include('password')`.

Use `ignore()` for what nobody should read back later:

```php
use IonDonos\Reconcile\Eloquent\LogsChanges;
use IonDonos\Reconcile\Eloquent\Reconcilable;
use IonDonos\Reconcile\Eloquent\Reconciliation;

class Customer extends Model
{
    use LogsChanges;
    use Reconcilable;

    public function reconcile(Reconciliation $settings): Reconciliation
    {
        return $settings->ignore('notes');
    }
}
```

These are the same settings as for a merge. So a merge leaves `notes` out too.

Changes that don't go through the model are not logged, such as `Customer::query()->update([...])`. [Limits](limits.md#the-change-log) has the whole list.

## Merges

When you [merge](merging-models.md) two customers, each of them gets one entry. You don't have to do anything for it.

The customer you keep shows what it took, and from whom:

```php
$customer1->history()->first()->toArray();
// [
//   'event' => 'merged',
//   'at' => '2026-12-16T14:05:00+00:00',
//   'by' => ['type' => 'App\Models\User', 'id' => 7],
//   'changes' => [
//     ['path' => 'phone', 'kind' => 'changed', 'old' => null, 'new' => '06 12345678'],
//   ],
//   'merge' => [
//     'from' => 2,
//     'moved' => ['orders' => ['2', '3']],
//     'leftBehind' => ['orders' => []],
//     'deleted' => ['orders' => []],
//     'retired' => 'soft_delete',
//   ],
// ]
```

The other customer shows where it went:

```php
$customer2->history()->first()->merge; // ['into' => 1, 'retired' => 'soft_delete']
```

If the merge deletes customer 2 for good, its entry also holds its last values.

Orders that move get no entry of their own, because they move in bulk. Do you want one for each order? Add `LogsChanges` to `Order`, and name the relation with `rowByRow: true`.

The entries are saved in the same transaction as the merge. If the merge fails, there are no entries.

## Who did it

`by` is the user who was logged in. It's `null` when nobody was, for example in a queued job or a command.

With version 5 of spatie's package, you can name someone yourself:

```php
use Spatie\Activitylog\Facades\Activity;

Activity::defaultCauser($user, fn () => $customer->update(['phone' => '06 12345678']));
```

In version 4 that is `CauserResolver::setCauser($user)`.

Spatie's log can only name a user that is an Eloquent model. If your app logs in users of another kind, such as Laravel's `GenericUser`, use our own table.

## Delete entries

The log holds real names, phone numbers and other personal data. Deleting a customer doesn't delete its entries. If someone asks you to remove their data, remove these too.

**With the log of spatie:**

```php
use Spatie\Activitylog\Models\Activity;

// everything about one customer
Activity::query()->where('log_name', 'reconcile')->whereMorphedTo('subject', $customer)->delete();
```

```bash
# everything older than a year
php artisan activitylog:clean reconcile --days=365
```

**With our own table:**

```php
use Illuminate\Support\Facades\DB;

// everything about one customer
DB::table('reconcile_changes')
    ->where('record_type', $customer->getMorphClass())
    ->where('record_id', (string) $customer->getKey())
    ->delete();

// everything older than a year
DB::table('reconcile_changes')->where('created_at', '<', now()->subYear())->delete();
```

A customer that was merged into another one has entries too. If it's soft-deleted, find it with `Customer::withTrashed()`. If it's gone, [its key is enough](#the-history-of-a-record-that-is-gone).

## Use your own log

Write a class with two methods: `write()` saves an entry, and `of()` gives the entries of one record, newest first.

It can build on one of the two logs above. This one also warns you when a record is deleted:

```php
namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use IonDonos\Reconcile\Log\ChangeLog;
use IonDonos\Reconcile\Log\LogEntry;
use IonDonos\Reconcile\Log\LogEvent;
use IonDonos\Reconcile\Log\SpatieChangeLog;

final class WarnAboutDeletes implements ChangeLog
{
    public function __construct(private SpatieChangeLog $log) {}

    public function write(Model $record, LogEntry $entry): void
    {
        $this->log->write($record, $entry);

        if ($entry->event === LogEvent::Deleted) {
            Log::warning(class_basename($record).' '.$record->getKey().' was deleted.');
        }
    }

    public function of(Model $record, ?int $limit = null): Collection
    {
        return $this->log->of($record, $limit);
    }
}
```

Set it in `config/reconcile.php`:

```php
'change_log' => \App\Support\WarnAboutDeletes::class,
```

Do you want to store the entries somewhere else entirely? Save `event`, `old`, `new`, `at`, `by` and `merge`, and make a `new LogEntry(...)` from them in `of()`. All of them can be stored as JSON, except `at`, which is a date.

If `write()` throws an error, the save throws it too. During a merge, that stops the whole merge.
