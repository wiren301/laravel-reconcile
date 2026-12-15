# When two values are the same

Two values can be written differently and still mean the same. `42` and `"42"` are the same number, and that shouldn't show up as a difference. So every type has a rule for what counts as the same.

A rule is only used to compare. It never changes a value in your database.

## The standard rules

| Type | These are the same |
|---|---|
| Text | `" Jan "` and `"Jan"`: spaces around it don't count. In a field that can be `null`, empty text and `null` are the same too. |
| Whole number | `42` and `"42"` |
| Decimal | `"10.50"` and `"10.5"` |
| Yes/no | `true`, `1`, `"1"`, `"true"` and `"yes"`. The same goes for `false` and its variants. |
| Enum (backed) | The case and its stored value |
| Date and time | The same moment, to the microsecond, also when it's written in another time zone |
| JSON | The same content with the keys in another order. The order of a list does count. |
| Object inside an object | Compared field by field. If one of the two is `null`, the whole object is one difference. |
| List of objects | Items with the same key belong together and are compared field by field |
| List of plain values | The same values in another order |

A list can't hold the same key or the same plain value twice. That throws an error.

You can switch off the standard rule of a type in the [config file](extending.md#the-config-file), under `type_defaults`.

## Extra rules

You add these to a field yourself.

| Rule | These are the same |
|---|---|
| `IgnoreCase` | `Jan@Example.nl` and `jan@example.nl` |
| `Phone('NL')` | `06 12345678` and `+31612345678`. `NL` is the country for numbers without a country code. An extension is part of the number. |

On a model:

```php
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Rules\Phone;

$settings
    ->rule('email', new IgnoreCase)
    ->rule('phone', new Phone('NL'));
```

On a plain class, put it above or in front of the property:

```php
#[IgnoreCase] public ?string $email,
#[Phone('NL')] public ?string $phone,
```

A field can have more than one rule. They run in the order you give them.

`Phone` needs one more package, and throws `MissingPackage` without it:

```bash
composer require giggsey/libphonenumber-for-php
```

You can also [write your own rule](extending.md#write-your-own-rule).

## Values that can't be read

Sometimes a value doesn't fit its type, such as `"abc"` in a number field. Then `UnreadableValue` is thrown. The message names the class, the field and the type that was found. It doesn't show the value itself, because that may be private.
