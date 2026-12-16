<?php

use IonDonos\Reconcile\Core\FillBlanks;
use IonDonos\Reconcile\Log\SpatieChangeLog;

return [
    'describers' => [],

    'type_defaults' => [
        'text' => true,
        'integer' => true,
        'decimal' => true,
        'boolean' => true,
        'enum' => true,
        'datetime' => true,
        'json' => true,
    ],

    'default_pick' => FillBlanks::class,

    'change_log' => SpatieChangeLog::class,
];
