<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

/**
 * The same list in each way that laravel-data can be told what is in it.
 *
 * @property OrderInfo[] $onClass
 */
final class ListsInfo extends Data
{
    /** @var OrderInfo[] */
    public array $brackets = [];

    /** @var OrderInfo[]|Optional */
    public array|Optional $optional;

    /** @var Lazy|Collection<int, OrderInfo> */
    public Lazy|Collection $lazy;

    public array $onClass = [];

    /** @var DataCollection<int, OrderInfo> */
    public DataCollection $documented;

    /**
     * @param  OrderInfo[]  $onConstructor
     */
    public function __construct(
        #[DataCollectionOf(OrderInfo::class)]
        public DataCollection $collection,
        #[DataCollectionOf(OrderInfo::class)]
        public array $attribute,
        #[DataCollectionOf(OrderInfo::class)]
        public Collection $laravel,
        public array $onConstructor,
        /** @var string[] */
        public array $tags = [],
    ) {
        $this->lazy = new Collection;
        $this->documented = new DataCollection(OrderInfo::class, []);
    }
}
