<?php

use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Eloquent\ColumnTypes;

it('maps column type names from every database', function (string $name, string $type, FieldType $expected) {
    expect(ColumnTypes::fieldType($name, $type))->toBe($expected);
})->with([
    ['int8', 'bigint', FieldType::Integer], ['bigint', 'bigint unsigned', FieldType::Integer], ['integer', 'integer', FieldType::Integer],
    ['tinyint', 'tinyint(1)', FieldType::Boolean], ['tinyint', 'tinyint(4)', FieldType::Integer], ['bool', 'boolean', FieldType::Boolean],
    ['numeric', 'numeric(8,2)', FieldType::Decimal], ['double', 'double', FieldType::Decimal], ['float8', 'double precision', FieldType::Decimal],
    ['timestamptz', 'timestamp(0) with time zone', FieldType::DateTime], ['datetime', 'datetime', FieldType::DateTime], ['date', 'date', FieldType::DateTime],
    ['jsonb', 'jsonb', FieldType::Json], ['json', 'json', FieldType::Json],
    ['varchar', 'varchar(255)', FieldType::Text], ['uuid', 'uuid', FieldType::Text], ['time', 'time', FieldType::Text],
    ['BIGINT', 'BIGINT', FieldType::Integer], ['TINYINT', 'TINYINT(1)', FieldType::Boolean], ['double precision', 'double precision', FieldType::Decimal],
]);
