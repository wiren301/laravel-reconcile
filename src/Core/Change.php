<?php

namespace IonDonos\Reconcile\Core;

final readonly class Change
{
    /**
     * @param  list<string|ItemKey>  $segments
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
     */
    public static function render(array $segments): string
    {
        $path = '';

        foreach ($segments as $segment) {
            $path .= $segment instanceof ItemKey ? '['.$segment.']' : ($path === '' ? '' : '.').$segment;
        }

        return $path;
    }
}
