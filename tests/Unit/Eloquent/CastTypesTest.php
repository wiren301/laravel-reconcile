<?php

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Eloquent\CastTypes;
use IonDonos\Reconcile\Tests\Fixtures\ShoutCast;
use IonDonos\Reconcile\Tests\Fixtures\Status;

it('maps casts to field types', function (string $cast, ?FieldType $expected) {
    expect(CastTypes::fieldType($cast))->toBe($expected);
})->with([
    ['int', FieldType::Integer], ['integer', FieldType::Integer],
    ['real', FieldType::Decimal], ['float', FieldType::Decimal], ['double', FieldType::Decimal], ['decimal:2', FieldType::Decimal],
    ['bool', FieldType::Boolean], ['boolean', FieldType::Boolean],
    ['date', FieldType::DateTime], ['datetime', FieldType::DateTime], ['immutable_date', FieldType::DateTime], ['immutable_datetime', FieldType::DateTime],
    ['timestamp', FieldType::DateTime], ['datetime:Y-m-d', FieldType::DateTime], ['date:Y-m-d', FieldType::DateTime], ['immutable_datetime:Y-m-d', FieldType::DateTime],
    ['array', FieldType::Json], ['json', FieldType::Json], ['object', FieldType::Json], ['collection', FieldType::Json],
    ['encrypted:array', FieldType::Json], ['encrypted:collection', FieldType::Json], ['encrypted:object', FieldType::Json],
    [AsArrayObject::class, FieldType::Json], [AsCollection::class, FieldType::Json],
    [AsEncryptedArrayObject::class, FieldType::Json], [AsEncryptedCollection::class, FieldType::Json],
    ['string', FieldType::Text], ['encrypted', FieldType::Text], ['hashed', FieldType::Text],
    [Status::class, FieldType::Enum],
    [ShoutCast::class, null],
]);

it('knows which casts keep a value encrypted', function (string $cast, bool $expected) {
    expect(CastTypes::isEncrypted($cast))->toBe($expected);
})->with([
    ['encrypted', true], ['Encrypted', true], ['encrypted:array', true], ['encrypted:collection', true], ['encrypted:object', true],
    [AsEncryptedArrayObject::class, true], [AsEncryptedCollection::class, true],
    ['string', false], ['array', false], ['hashed', false], [AsCollection::class, false], [ShoutCast::class, false],
]);
