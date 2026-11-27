<?php

arch('the core stays free of Laravel')
    ->expect(['IonDonos\Reconcile\Core', 'IonDonos\Reconcile\Exceptions'])
    ->not->toUse(['Illuminate', 'Laravel', 'Orchestra']);

arch('no debugging calls are left')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();
