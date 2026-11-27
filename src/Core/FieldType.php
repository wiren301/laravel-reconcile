<?php

namespace IonDonos\Reconcile\Core;

enum FieldType: string
{
    case Text = 'text';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Enum = 'enum';
    case DateTime = 'datetime';
    case Json = 'json';
    case Record = 'record';
    case RecordList = 'record_list';
    case ValueList = 'value_list';
}
