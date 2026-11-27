<?php

namespace IonDonos\Reconcile\Core;

enum ChangeKind: string
{
    case Changed = 'changed';
    case Added = 'added';
    case Removed = 'removed';
}
