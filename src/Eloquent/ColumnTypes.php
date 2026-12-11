<?php

namespace IonDonos\Reconcile\Eloquent;

use IonDonos\Reconcile\Core\FieldType;

/** @internal */
final class ColumnTypes
{
    public static function fieldType(string $typeName, string $type): FieldType
    {
        $name = strtolower($typeName);

        return match (true) {
            $name === 'tinyint' => str_starts_with(strtolower($type), 'tinyint(1)') ? FieldType::Boolean : FieldType::Integer,
            in_array($name, ['integer', 'int', 'bigint', 'smallint', 'mediumint', 'int2', 'int4', 'int8', 'serial', 'bigserial'], true) => FieldType::Integer,
            in_array($name, ['bool', 'boolean'], true) => FieldType::Boolean,
            in_array($name, ['numeric', 'decimal', 'float', 'float4', 'float8', 'double', 'real', 'double precision'], true) => FieldType::Decimal,
            in_array($name, ['date', 'datetime', 'datetime2', 'timestamp', 'timestamptz'], true) => FieldType::DateTime,
            in_array($name, ['json', 'jsonb'], true) => FieldType::Json,
            default => FieldType::Text,
        };
    }
}
