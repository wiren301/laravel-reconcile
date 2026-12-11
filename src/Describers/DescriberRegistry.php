<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Exceptions\CannotDescribe;

/** @internal */
final readonly class DescriberRegistry
{
    /**
     * @param  list<Describer>  $describers
     */
    public function __construct(private array $describers) {}

    public function for(object|string $subject): Describer
    {
        foreach ($this->describers as $describer) {
            if ($describer->supports($subject)) {
                return $describer;
            }
        }

        throw CannotDescribe::noDescriber(is_object($subject) ? $subject::class : $subject);
    }
}
