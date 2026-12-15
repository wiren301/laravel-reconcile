<?php

namespace IonDonos\Reconcile\Eloquent;

enum ConflictKind: string
{
    case UnknownLink = 'unknown_link';
    case SelfLink = 'self_link';
    case UniqueClash = 'unique_clash';
    case UniqueValueHeldElsewhere = 'unique_value_held_elsewhere';
    case UniqueValueCannotClear = 'unique_value_cannot_clear';
    case UniqueValueReferenced = 'unique_value_referenced';
    case RelationsDisagree = 'relations_disagree';
    case KeptRowTrashed = 'kept_row_trashed';
    case DeleteCascades = 'delete_cascades';
    case DeleteBlocked = 'delete_blocked';
    case DeleteNullifies = 'delete_nullifies';
    case DeleteTakesOthers = 'delete_takes_others';
}
