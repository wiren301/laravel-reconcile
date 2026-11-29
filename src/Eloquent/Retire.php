<?php

namespace IonDonos\Reconcile\Eloquent;

enum Retire: string
{
    case SoftDelete = 'soft_delete';
    case Mark = 'mark';
    case Delete = 'delete';
}
