# Extending

- [The config file](#the-config-file)
- [Write your own rule](#write-your-own-rule)
- [Change the default choices](#change-the-default-choices)
- [Describe a class it can't read](#describe-a-class-it-cant-read)

## The config file

You only need it to change one of the settings below.

```bash
php artisan vendor:publish --tag=reconcile-config
```

This creates `config/reconcile.php`:

| Setting | What it does |
|---|---|
| `type_defaults` | Switches the [standard rule](same-values.md#the-standard-rules) of a type on or off |
| `default_pick` | The class that makes the default choices in every plan |
| `describers` | Classes that tell the package how to read your own classes |
| `change_log` | The class that keeps the [change log](change-log.md#use-your-own-log) |

## Write your own rule

A rule turns a value into the form that should be compared. Two values are the same when their forms are the same.

This one ignores spaces inside a postcode, so `1234 AB` and `1234AB` are the same:

```php
namespace App\Rules;

use Attribute;
use IonDonos\Reconcile\Core\Rule;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class IgnoreSpaces implements Rule
{
    public function normalize(mixed $value): mixed
    {
        return is_string($value) ? str_replace(' ', '', $value) : $value;
    }
}
```

Use it on a model with `->rule('postcode', new IgnoreSpaces)`, or on a plain class as `#[IgnoreSpaces]`. The `#[Attribute]` line is only needed for a plain class.

The stored value doesn't change. The rule is only used to compare.

## Change the default choices

By default an empty field is filled in, and a field with a value stays. The class `FillBlanks` does that.

Write your own class when you want something else. This one never takes a phone number, and leaves the rest to `FillBlanks`:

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
        if ($change->path() === 'phone') {
            return Choice::Keep;
        }

        return $this->fillBlanks->choose($change, $sameness);
    }
}
```

Then set it in `config/reconcile.php`:

```php
'default_pick' => NeverTakePhone::class,
```

It's asked about every difference, also about rows that only the kept record has. For those, the only possible answer is `Choice::Keep`.

To change the choices of just one plan, use [`pickUsing()`](merging-models.md#choose-what-the-kept-record-takes).

## Describe a class it can't read

Some classes don't say enough about their values. This `Money` class keeps its amount as text, so `1.0` and `1.00` would be a difference:

```php
final class Money
{
    public function __construct(private string $amount, private string $currency) {}

    public function amount(): string
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }
}
```

A **describer** tells the package what to compare. It answers three questions:

```php
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Describers\Describer;

final class MoneyDescriber implements Describer
{
    // Is this class mine?
    public function supports(object|string $subject): bool
    {
        return is_a($subject, Money::class, true);
    }

    // Which fields does it have?
    public function shape(string $class): Shape
    {
        return new Shape($class, [
            new Field('amount', FieldType::Decimal, nullable: false),
            new Field('currency', FieldType::Text, nullable: false),
        ]);
    }

    // What are the values of this object?
    public function snapshot(object $subject): Snapshot
    {
        return new Snapshot($this->shape($subject::class), [
            'amount' => $subject->amount(),
            'currency' => $subject->currency(),
        ]);
    }
}
```

Then set it in `config/reconcile.php`:

```php
'describers' => [MoneyDescriber::class],
```

Good to know:

- Give `snapshot()` a value for every field. A field you leave out counts as `null`.
- Can your object also say nothing about a field? That isn't the same as `null`. Name such a field in `missing:`, for example `new Snapshot($shape, $values, missing: ['phone'])`. It then works as [a value that isn't given](laravel-data.md#a-value-that-isnt-given).
- A describer is only used for the two objects you compare, not for objects inside them. So `MoneyDescriber` doesn't help for a `Money` inside an `OrderData`. Write a describer for `OrderData` then, as in the last point below.
- This is enough for `diff()`. For `merge()` the package must also be able to build a new object. Add the interface `IonDonos\Reconcile\Describers\Rebuilds`, whose `rebuild()` method gets the plan and returns the merged object.
- For an object inside the object, use a field of type `FieldType::Record` and give a `Snapshot` as its value. For a list of objects, use `FieldType::RecordList` and a list of `Snapshot`s. Both fields need a `shape:`, and the shape of a list item needs a `key:`.
