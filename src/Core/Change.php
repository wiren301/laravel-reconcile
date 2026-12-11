<?php

namespace IonDonos\Reconcile\Core;

final readonly class Change
{
    /**
     * @param  list<string|ItemKey>  $segments
     *
     * @internal
     */
    public function __construct(
        public array $segments,
        public ChangeKind $kind,
        public mixed $old,
        public mixed $new,
        public Field $field,
    ) {}

    public function path(): string
    {
        return self::render($this->segments);
    }

    /**
     * @param  list<string|ItemKey>  $segments
     *
     * @internal
     */
    public static function render(array $segments): string
    {
        $path = '';

        foreach ($segments as $segment) {
            $path .= match (true) {
                ! $segment instanceof ItemKey => ($path === '' ? '' : '.').$segment,
                // In front of the bracket, because inside it any text can be a value.
                $segment->group !== null => ':'.$segment->group.'['.$segment.']',
                default => '['.$segment.']',
            };
        }

        return $path;
    }
}
