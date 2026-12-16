<?php

use IonDonos\Reconcile\Attributes\Key;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Facades\Reconcile;
use Spatie\LaravelData\Data;

dataset('animals', [
    'Data classes' => [AnimalInfo::class, DogInfo::class, CatInfo::class, ZooInfo::class],
    'plain classes' => [AnimalData::class, DogData::class, CatData::class, ZooData::class],
]);

it('compares what only the class of the object has', function (string $animal, string $dog, string $cat, string $zoo) {
    $merge = Reconcile::merge(new $zoo(new $dog(1, 'Rex', 'labrador'), [new $dog(2, 'Bo', 'boxer')]), new $zoo(new $dog(1, 'Rex', 'poodle'), [new $dog(2, 'Bo', 'beagle')]));
    expect($merge->changes()->toArray())->toBe([
        ['path' => 'star.breed', 'kind' => 'changed', 'old' => 'labrador', 'new' => 'poodle'],
        ['path' => 'others[2].breed', 'kind' => 'changed', 'old' => 'boxer', 'new' => 'beagle'],
    ])->and($merge->pick('star.breed', Choice::Take)->pick('others[2].breed', Choice::Take)->result())
        ->toEqual(new $zoo(new $dog(1, 'Rex', 'poodle'), [new $dog(2, 'Bo', 'beagle')]));
})->with('animals');

it('compares such an object on its own', function (string $animal, string $dog) {
    expect(paths(Reconcile::diff(new $dog(1, 'Rex', 'labrador'), new $dog(1, 'Max', 'poodle'))))->toEqualCanonicalizing(['name', 'breed']);
})->with('animals');

it('reports two objects of different classes as one change', function (string $animal, string $dog, string $cat, string $zoo) {
    $keep = new $zoo(new $dog(1, 'Rex', 'labrador'), [new $dog(2, 'Bo', 'boxer'), new $animal(3, 'Kim')]);
    $other = new $zoo($tom = new $cat(1, 'Rex'), [$minoes = new $cat(2, 'Bo'), new $animal(3, 'Kim')]);
    $merge = Reconcile::merge($keep, $other);
    expect(kinds($merge->changes()))->toBe(['star' => 'changed', 'others[2]' => 'changed'])
        ->and($merge->picks())->toBe(['star' => 'keep', 'others[2]' => 'keep'])
        ->and($merge->result())->toEqual($keep);

    $taken = $merge->pick('star', Choice::Take)->pick('others[2]', Choice::Take)->result();
    expect($taken->star)->toBe($tom)->and($taken->others[0])->toBe($minoes)->and($taken->others[1])->toEqual(new $animal(3, 'Kim'))->and($taken->others)->toHaveCount(2);
})->with('animals');

it('compares an object as the declared class when that has all there is to compare', function () {
    $zoo = fn (string $title) => new ZooData(new class($title) extends AnimalData
    {
        public function __construct(string $title)
        {
            parent::__construct(1, $title);
        }
    }, []);
    expect(paths(Reconcile::diff($zoo('Rex'), $zoo('Max'))))->toBe(['star.name']);
});

it('refuses an object with something to compare that cannot be read', function () {
    $animal = fn () => new class(1, 'Rex') extends AnimalData
    {
        public int|string $chip = 1;
    };
    expect(fn () => Reconcile::diff(new ZooData($animal(), []), new ZooData($animal(), [])))->toThrow(CannotDescribe::class, 'chip');
});

class AnimalInfo extends Data
{
    public function __construct(#[Key] public int $id, public string $name) {}
}

final class DogInfo extends AnimalInfo
{
    public function __construct(int $id, string $name, public string $breed)
    {
        parent::__construct($id, $name);
    }
}

final class CatInfo extends AnimalInfo {}

final class ZooInfo extends Data
{
    /** @param  AnimalInfo[]  $others */
    public function __construct(public AnimalInfo $star, public array $others) {}
}

class AnimalData
{
    public function __construct(#[Key] public int $id, public string $name) {}
}

final class DogData extends AnimalData
{
    public function __construct(int $id, string $name, public string $breed)
    {
        parent::__construct($id, $name);
    }
}

final class CatData extends AnimalData {}

final class ZooData
{
    /** @param  AnimalData[]  $others */
    public function __construct(public AnimalData $star, public array $others) {}
}
