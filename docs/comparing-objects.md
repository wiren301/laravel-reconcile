# Comparing objects

You can compare and merge plain PHP objects too, without a model or a database. (For classes of `spatie/laravel-data`, see [Objects of laravel-data](laravel-data.md).) This helps when your app works with data classes, for example to see what an API sent you that differs from what you have.

## Write the class

The package reads the public properties in the constructor:

```php
use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Rules\IgnoreCase;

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
        /** @var list<OrderData> */
        public array $orders,
        /** @var list<string> */
        public array $tags,
    ) {}
}
```

Two things to add for lists:

- **Say what's in the list**, with `@var list<OrderData>` or `@var OrderData[]`. PHP itself only knows it's an array.
- **Mark the key of each item** with `#[Key]`. That's how the package knows that order 1 in one list is order 1 in the other. You can mark more than one property, and then they form the key together.

`#[IgnoreCase]` is optional. It says that capitals don't matter in the email: see [When two values are the same](same-values.md).

## Compare two objects

```php
use IonDonos\Reconcile\Facades\Reconcile;

$before = new CustomerData(
    name: 'Jan',
    email: 'Jan@Example.nl',
    orders: [new OrderData(1, 'open')],
    tags: ['vip'],
);

$after = new CustomerData(
    name: 'Jan',
    email: 'jan@example.nl',
    orders: [new OrderData(1, 'paid'), new OrderData(2, 'open')],
    tags: ['vip', 'news'],
);

$changes = Reconcile::diff($before, $after);

$changes->toArray();
// [
//   ['path' => 'orders[1].status', 'kind' => 'changed', 'old' => 'open', 'new' => 'paid'],
//   ['path' => 'orders[2]', 'kind' => 'added', 'old' => null, 'new' => ['id' => 2, 'status' => 'open']],
//   ['path' => 'tags[news]', 'kind' => 'added', 'old' => null, 'new' => 'news'],
// ]
```

The **path** says where the difference is: `orders[1].status` is the status of the order with key 1. The email isn't in the list, because only the capitals differ.

You can also ask:

```php
$changes->isEmpty();               // false
$changes->count();                 // 3
$changes->find('orders[1].status'); // that one difference, or null
```

## Merge two objects

`merge()` makes a plan, as it does for models. `result()` builds a new object from it:

```php
use IonDonos\Reconcile\Core\Choice;

$merged = Reconcile::merge($before, $after)
    ->pick('orders[1].status', Choice::Take)
    ->result();

// orders: OrderData(1, 'paid') and OrderData(2, 'open')
// tags: 'vip' and 'news'
```

`$before` and `$after` stay as they were.

The default choices are the same as for models. An empty field is filled in, a field with a value stays, and new list items are added. That's why order 2 and the tag `news` are in the result without a `pick()`.

`picks()`, `pick()`, `withPicks()` and `pickUsing()` work [as they do for models](merging-models.md#choose-what-the-kept-record-takes). To see the outcome before you build the object, use `taken()` and `left()`. They list the differences that go in and the ones that don't.

## Classes it can't read

The package doesn't guess. It throws `CannotDescribe`, with the name of the class, when:

- the constructor has no public properties,
- a property is `mixed`, or has more than one type (`?string` is fine, `int|string` isn't),
- an array doesn't say what's in it, or names a class that doesn't exist,
- an enum has no stored values.

Two things only matter when you merge. The package then builds a new object, and throws `CannotDescribe` when it can't do that without losing something:

- a list has text keys, such as `['first' => $order]`,
- an object inside yours is of a class that extends the declared one, and its constructor asks for something else than its properties.

For such a class you can [tell the package what to compare](extending.md#describe-a-class-it-cant-read).
