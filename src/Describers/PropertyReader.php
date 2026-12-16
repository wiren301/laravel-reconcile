<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Exceptions\CannotDescribe;
use ReflectionClass;

/** @internal */
interface PropertyReader
{
    /**
     * @param  ReflectionClass<object>  $class
     * @return list<ClassProperty> empty when the class has nothing to compare
     *
     * @throws CannotDescribe for a property that can't be compared, or not be given back in a merge
     */
    public function properties(ReflectionClass $class): array;

    /**
     * What a class needs at least one of, for the error when it has none.
     */
    public function needs(): string;
}
