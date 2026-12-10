<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Classes;

/**
 * Lists of types that PHPStan knows. Only `list<string>` and the like are lists of values, the others are compared whole.
 *
 * @template T
 *
 * @template-covariant TItem of object
 *
 * @phpstan-template TOther of array<string, mixed>
 *
 * @phpstan-type Line array{id: int}
 *
 * @psalm-type Row = array{id: int}
 *
 * @phpstan-import-type Place from OrderData
 * @phpstan-import-type Place from OrderData as Location
 */
final class DocumentedTypesData
{
    /**
     * @template TOwn
     *
     * @param  list<TOwn>  $own
     * @param  list<string>  $texts
     * @param  list<non-empty-string>  $filled
     * @param  list<class-string<OrderData>>  $classes
     * @param  list<int>  $numbers
     * @param  list<int<1, 5>>  $range
     */
    public function __construct(
        public array $own,
        public array $texts,
        public array $filled,
        public array $classes,
        public array $numbers,
        public array $range,
        /** @var list<T> */
        public array $template,
        /** @var list<TItem> */
        public array $covariant,
        /** @var list<TOther> */
        public array $prefixed,
        /** @var list<Line> */
        public array $alias,
        /** @var list<Row> */
        public array $psalmAlias,
        /** @var list<Place> */
        public array $imported,
        /** @var list<Location> */
        public array $renamed,
        /** @var list<number> */
        public array $number,
        /** @var list<empty> */
        public array $empty,
        /** @var list<noreturn> */
        public array $nothing,
        /** @var list<scalar> */
        public array $scalar,
        /** @var list<object> */
        public array $object,
        /** @var list<array{id: int, name?: string}> */
        public array $shape,
        /** @var list<object{id: int}> */
        public array $objectShape,
        /** @var list<list<string>> */
        public array $nested,
        /** @var list<string|int> */
        public array $union,
        /** @var list<OrderData|null> */
        public array $nullable,
        /** @var list<\Countable> */
        public array $interface,
        /** @var list<Suit> */
        public array $enum,
        /** @var list<self> */
        public array $self,
        /** @var list<OrderData::*> */
        public array $constant,
        /** @var list<'a'|'b'> */
        public array $literals,
        /** @var list<float> */
        public array $decimals,
        /** @var OrderData[] */
        public array $brackets,
        /** @var array<string, Missing> */
        public array $map,
    ) {}
}
