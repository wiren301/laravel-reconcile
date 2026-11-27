<?php

use IonDonos\Reconcile\Core\FillBlanks;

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
];
