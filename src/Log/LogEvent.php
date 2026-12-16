<?php

namespace IonDonos\Reconcile\Log;

enum LogEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case Merged = 'merged';
}
