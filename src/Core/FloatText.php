<?php

namespace IonDonos\Reconcile\Core;

/**
 * The one way a float becomes text here. PHP's own conversion drops or adds digits by the precision setting.
 *
 * @internal
 */
final class FloatText
{
    /**
     * The shortest text that reads back as the same float, with a dot whatever the locale is.
     */
    public static function of(float $value): string
    {
        return sprintf('%.*H', -1, $value);
    }
}
