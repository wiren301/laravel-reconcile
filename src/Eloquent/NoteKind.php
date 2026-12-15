<?php

namespace IonDonos\Reconcile\Eloquent;

enum NoteKind: string
{
    case RowsBelow = 'rows_below';
    case EmptyLink = 'empty_link';
}
