<?php

namespace IonDonos\Reconcile\Core;

enum Choice: string
{
    case Keep = 'keep';
    case Take = 'take';
    case Leave = 'leave';
    case Delete = 'delete';
}
