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

Say what's in a list in any way that laravel-data understands: `#[DataCollectionOf(OrderData::class)]`, `@var OrderData[]` or `@var list<OrderData>`. The list can be an array, a `Collection` or a `DataCollection`.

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

## What happens with…

| | When comparing | In the merged object |
|---|---|---|
| `#[Computed]` | left out | worked out again |
| `#[Hidden]` | left out, so a secret doesn't show up in a list of differences | the value you had |
| `Lazy` | the value is fetched, which can run a query | still lazy, unless something inside it changed |
| a mapped name, such as `phone_number` | the path has the PHP name, `phone` | |
| a cast | | doesn't run again: the values are used as they are |
| `include()`, `additional()` and `wrap()` | left out | not set |

## What it can't read

You get a `CannotDescribe` error that names the property when:

- a property has more than one type next to `null`, `Optional` and `Lazy`, such as `int|string`, or is `mixed`,
- a list can be `null`. Use an empty list, or `Optional`,
- a list holds objects under text keys, such as `array<string, OrderData>`,
- a property holds one page of a list, such as a paginator,
- a `#[Key]` is `Optional`, `Lazy`, hidden or computed,
- the class is abstract,
- the constructor asks for something that isn't a property.

`Lazy::inertia()`, `Lazy::inertiaDeferred()` and `Lazy::closure()` don't work either. They give something for an Inertia page instead of the value, and you get an `UnreadableValue` error.
