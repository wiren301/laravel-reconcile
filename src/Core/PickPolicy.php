<?php

namespace IonDonos\Reconcile\Core;

interface PickPolicy
{
    public function choose(Change $change, Sameness $sameness): Choice;
}
