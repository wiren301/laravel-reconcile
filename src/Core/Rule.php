<?php

namespace IonDonos\Reconcile\Core;

interface Rule
{
    public function normalize(mixed $value): mixed;
}
