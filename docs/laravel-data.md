# Objects of laravel-data

Do you use [spatie/laravel-data](https://spatie.be/docs/laravel-data)? Then you can compare and merge its objects too. There is nothing to set up. You need laravel-data 4.23 or newer.

## Example

A customer is in your database. An API sends you new data about the same customer, and you want to know what's new.

```php
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

final class CustomerData extends Data
{
    public function __construct(
        public string $name,
        public string|Optional|null $email,
        public string|Optional|null $phone,
    ) {}
}
```

```php
use IonDonos\Reconcile\Facades\Reconcile;

$have = CustomerData::from(['name' => 'Jan', 'email' => 'jan@example.nl']);
$new = CustomerData::from(['name' => 'Jan de Vries', 'phone' => '06 12345678']);

$merge = Reconcile::merge($have, $new);

$merge->changes()->toArray();
// [
//   ['path' => 'name', 'kind' => 'changed', 'old' => 'Jan', 'new' => 'Jan de Vries'],
//   ['path' => 'phone', 'kind' => 'added', 'old' => null, 'new' => '06 12345678'],
// ]

$merge->result();
// name: Jan
// email: jan@example.nl
// phone: 06 12345678
```

- **The phone was added**, because you had none.
- **The name stayed.** You can take the new one with `pick('name', Choice::Take)`.
- **The email isn't in the list.** The API said nothing about it, so it isn't a difference, and you keep yours.

In your app you would write `CustomerData::from($customer)` and `CustomerData::from($request)`. The rest is the same as for [plain objects](comparing-objects.md).

## A value that isn't given

`Optional` is how laravel-data says "this wasn't given". That isn't the same as `null`, which says "there is none".

| You have | Comes in | Difference | After the merge |
|---|---|---|---|
| not given | `06 123` | added | `06 123` |
| `null` | `06 123` | changed | `06 123` |
| `06 123` | `06 999` | changed | `06 123`, unless you take the other |
| `06 123` | not given | none | `06 123` |
| `06 123` | `null` | changed | `06 123`, unless you take the other |
| not given | `null` | none | not given |

For something that was added you choose between `Choice::Take` and `Choice::Leave`. For a change it's `Choice::Keep` or `Choice::Take`.

## Lists

Say what's in a list in one of these ways:

- `#[DataCollectionOf(OrderData::class)]` on the property,
- `@var` on the property, `@param` on the constructor or `@property` on the class, with `OrderData[]`, `list<OrderData>` or `Collection<int, OrderData>`.

The list can be an array, a `Collection` or a `DataCollection`.

The items need a `#[Key]`, so the package knows which two belong together:

```php
use IonDonos\Reconcile\Attributes\Key;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

final class OrderData extends Data
{
    public function __construct(
        #[Key] public int $id,
        public string $status,
    ) {}
}

final class BasketData extends Data
{
    public function __construct(
        #[DataCollectionOf(OrderData::class)]
        public DataCollection $orders,
    ) {}
}
```

Inside an order that both sides have, a value that wasn't given is filled in, as above. A `null` there isn't: it stays `null`, unless you take the other value.

The rest is the same as for [lists in plain objects](comparing-objects.md#lists).

## What happens with…

| | When comparing | In the merged object |
|---|---|---|
| `#[Computed]` | left out | worked out again |
| `#[Hidden]` | left out, so a secret doesn't show up in a list of differences | the value you had |
| `Lazy` | the value is fetched, which can run a query | still lazy, unless something inside it changed |
| a mapped name, such as `phone_number` | the path has the PHP name, `phone` | |
| a cast | | doesn't run again: the values are used as they are |
| `include()`, `additional()` and `wrap()` | left out | not set |
| a private or protected property outside the constructor | left out | not set, unless the constructor does it |

## What it can't read

You get a `CannotDescribe` error that names the class, and the property if it's about one, when:

- a property has more than one type next to `null`, `Optional` and `Lazy`, such as `int|string`, or is `mixed`,
- a list can be `null`. Use an empty list, or `Optional`,
- an array holds Data objects but isn't a list of them, such as `array<string, OrderData>`,
- a property holds one page of a list, such as a paginator,
- a `#[Key]` is `Optional`, `Lazy`, hidden or computed,
- two classes refer to each other, such as an order with its customer and a customer with its orders. `Lazy` doesn't help,
- a property is `readonly` and isn't in the constructor,
- the class is abstract,
- the constructor asks for something that isn't a property.

You get an `UnreadableValue` error when:

- a `Lazy` value can't be fetched, for example because the relation isn't loaded. Load it first,
- a value is `Lazy::inertia()`, `Lazy::inertiaDeferred()` or `Lazy::closure()`. Those give something for an Inertia page instead of the value.

A merge has [a few limits more](comparing-objects.md#what-it-cant-build).
