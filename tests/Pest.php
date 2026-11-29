<?php

use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\ChangeSet;
use IonDonos\Reconcile\Core\Diff;
use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AddressData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Status;
use IonDonos\Reconcile\Tests\TestCase;

uses(TestCase::class)->in('Feature');

function customerShape(): Shape
{
    $text = fn (string $name): Field => new Field($name, FieldType::Text, true);

    return new Shape('Customer', [
        $text('name'),
        $text('email'),
        new Field('address', FieldType::Record, true, shape: new Shape('Address', [$text('line'), $text('city')])),
        new Field('orders', FieldType::RecordList, false, shape: new Shape('Order', [
            new Field('id', FieldType::Integer, false),
            $text('status'),
        ], ['id'])),
        new Field('tags', FieldType::ValueList, false, itemType: FieldType::Text),
        new Field('postcodes', FieldType::RecordList, false, shape: new Shape('Postcode', [
            new Field('country', FieldType::Text, false),
            new Field('zip', FieldType::Text, false),
            $text('note'),
        ], ['country', 'zip'])),
    ]);
}

/**
 * @param  array<string, mixed>  $values
 */
function customer(array $values): Snapshot
{
    return snapshotOf(customerShape(), $values);
}

/**
 * @param  array<string, mixed>  $values
 */
function snapshotOf(Shape $shape, array $values): Snapshot
{
    foreach ($shape->fields as $field) {
        $value = $values[$field->name] ?? null;

        if ($field->type === FieldType::Record && is_array($value)) {
            $values[$field->name] = snapshotOf($field->shape ?? throw new LogicException, $value);
        } elseif ($field->type === FieldType::RecordList) {
            $values[$field->name] = array_map(
                fn (array $item): Snapshot => snapshotOf($field->shape ?? throw new LogicException, $item),
                $value ?? [],
            );
        }
    }

    return new Snapshot($shape, $values);
}

function diff(Snapshot $before, Snapshot $after): ChangeSet
{
    return (new Diff(new Sameness))->between($before, $after);
}

/**
 * @return list<string>
 */
function paths(ChangeSet $changes): array
{
    return array_map(fn (Change $change): string => $change->path(), $changes->all());
}

/**
 * @return array<string, string>
 */
function kinds(ChangeSet $changes): array
{
    $kinds = [];

    foreach ($changes as $change) {
        $kinds[$change->path()] = $change->kind->value;
    }

    return $kinds;
}

/**
 * @param  list<OrderData>  $orders
 * @param  list<string>  $tags
 */
function customerData(
    string $name = 'Jan',
    ?string $email = null,
    ?int $age = null,
    ?AddressData $address = null,
    array $orders = [],
    array $tags = [],
    ?Status $status = null,
    ?DateTimeImmutable $bornOn = null,
): CustomerData {
    return new CustomerData($name, $email, $age, $address, $orders, $tags, $status, $bornOn, []);
}

/**
 * @param  class-string  $class
 * @return list<string>
 */
function fieldNames(string $class): array
{
    return array_map(fn (Field $field): string => $field->name, Reconcile::shape($class)->fields);
}

/**
 * @return array{name: string, slug: string, email: string|null, region: string}
 */
function vendorRow(?string $name = null, ?string $slug = null, ?string $email = null, string $region = 'north'): array
{
    static $counter = 0;
    $counter++;

    return [
        'name' => $name ?? 'Vendor '.$counter,
        'slug' => $slug ?? 'vendor-'.$counter,
        'email' => $email,
        'region' => $region,
    ];
}
