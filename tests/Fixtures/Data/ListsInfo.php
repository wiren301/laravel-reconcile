<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Data;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
    public array|Optional $optional = [];

    /** @var list<string>|Optional */
    public array|Optional $optionalTags = [];

    /** @var Lazy|Collection<int, OrderInfo> */
    public Lazy|Collection $lazy;

    /** @var Lazy|EloquentCollection<int, OrderInfo> */
    public Lazy|EloquentCollection $lazyEloquent;

    /** @var Lazy|OrderInfo[] */
    public Lazy|array $lazyArray = [];

    /** @var Lazy|DataCollection<int, OrderInfo> */
    public Lazy|DataCollection $lazyData;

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
        /** @var list<string> */
        public array $tags = [],
    ) {
        $this->lazy = new Collection;
        $this->lazyEloquent = new EloquentCollection;
        $this->lazyData = new DataCollection(OrderInfo::class, []);
        $this->documented = new DataCollection(OrderInfo::class, []);
    }
}
