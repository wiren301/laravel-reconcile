<?php

use IonDonos\Reconcile\Describers\ClassDescriber;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Rules\IgnoreCase;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AbstractData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\AliasedListData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\BareArrayData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CollectionData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\ContractData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\CustomerData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\ExtraPropertyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\FloatKeyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\KeylessListData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\MixedData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NoConstructorData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NullableKeyData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\NullableListData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\OrderData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\ParamDocData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PostalData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\PureEnumData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\SelfReferencingData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\Suit;
use IonDonos\Reconcile\Tests\Fixtures\Classes\UnionData;
use IonDonos\Reconcile\Tests\Fixtures\Classes\UnpromotedData;

it('describes a class by its property types and doc comments', function () {
    $shape = (new ClassDescriber)->shape(CustomerData::class);
    expect(array_map(fn ($f) => [$f->name, $f->type->value, $f->nullable], $shape->fields))->toBe([
        ['name', 'text', false], ['email', 'text', true], ['age', 'integer', true], ['address', 'record', true],
        ['orders', 'record_list', false], ['tags', 'value_list', false], ['status', 'enum', true],
        ['bornOn', 'datetime', true], ['settings', 'json', false],
    ])->and($shape->field('orders')->shape->key)->toBe(['id'])
        ->and($shape->field('email')->rules[0])->toBeInstanceOf(IgnoreCase::class);
});

it('resolves short and aliased names, reads @param and Collections', function (string $class) {
    expect((new ClassDescriber)->shape($class)->field('orders')->shape->name)->toBe(OrderData::class);
})->with([AliasedListData::class, ParamDocData::class, CollectionData::class]);

it('collects a composite key in declaration order', function () {
    expect((new ClassDescriber)->shape(PostalData::class)->key)->toBe(['country', 'zip']);
});

it('refuses a class it cannot describe, naming class and property', function (string $class, string $mention) {
    expect(fn () => (new ClassDescriber)->shape($class))
        ->toThrow(CannotDescribe::class, $class)
        ->and(fn () => (new ClassDescriber)->shape($class))->toThrow(CannotDescribe::class, $mention);
})->with([
    [MixedData::class, 'value'], [UnionData::class, 'value'], [BareArrayData::class, 'items'],
    [KeylessListData::class, 'items'], [NullableListData::class, 'items'], [PureEnumData::class, 'suit'],
    [SelfReferencingData::class, 'parent'], [UnpromotedData::class, 'value'], [NullableKeyData::class, 'id'],
    [FloatKeyData::class, 'id'], [ExtraPropertyData::class, 'extra'], [NoConstructorData::class, 'name'],
    [AbstractData::class, 'abstract'], [ContractData::class, 'no describer'], [Suit::class, 'enum'],
]);
