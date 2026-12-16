<?php

use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use IonDonos\Reconcile\Facades\Reconcile;
use IonDonos\Reconcile\Tests\Fixtures\Php84\DecoratedInfo;
use IonDonos\Reconcile\Tests\Fixtures\Php84\HiddenScaledInfo;
use IonDonos\Reconcile\Tests\Fixtures\Php84\ScaledInfo;
use IonDonos\Reconcile\Tests\Fixtures\Php84\SetOnceChildData;
use IonDonos\Reconcile\Tests\Fixtures\Php84\SetOnceChildInfo;
use IonDonos\Reconcile\Tests\Fixtures\Php84\SetOnceHolder;
use IonDonos\Reconcile\Tests\Fixtures\Php84\SetOnceInfo;

if (PHP_VERSION_ID < 80400) {
    return;
}

require_once __DIR__.'/../Fixtures/Php84/hooks.php';

it('does not let a hook change a value for a second time', function (string $class) {
    $merge = Reconcile::merge(new $class('Jan', 5), new $class('Piet', 5))->pick('name', Choice::Take);
    expect(fn () => $merge->result())->toThrow(CannotDescribe::class, 'cannot describe price, a new object does not get the value it is built with');
})->with([ScaledInfo::class, HiddenScaledInfo::class]);

it('compares what a property shows, and keeps what it stores', function () {
    $make = function (string $name, string $title): DecoratedInfo {
        $info = new DecoratedInfo($name, 'new');
        $info->title = $title;

        return $info;
    };
    $merge = Reconcile::merge($make('Jan', 'Mr'), $make('Piet', 'Dr'));
    expect($merge->changes()->find('title')->old)->toBe('<Mr!>')
        ->and($merge->pick('name', Choice::Take)->result())->name->toBe('Piet')->title->toBe('<Mr!>')->tag->toBe('<new>')
        ->and($merge->pick('title', Choice::Take)->result()->title)->toBe('<Dr!>');
});

it('keeps a value that only the class itself can set', function () {
    $holder = fn (int $amount) => new SetOnceHolder(new SetOnceChildData($amount));
    expect(Reconcile::merge($holder(1), $holder(2))->pick('price.amount', Choice::Take)->result())->toEqual($holder(2));

    $info = fn (int $amount, string $note) => new SetOnceInfo((new SetOnceChildInfo($amount))->note($note));
    $merge = Reconcile::merge($info(1, 'a'), $info(2, 'b'))->pick('price.amount', Choice::Take);
    expect(paths($merge->changes()))->toEqualCanonicalizing(['price.amount', 'price.note'])
        ->and($merge->result()->price)->toBeInstanceOf(SetOnceChildInfo::class)->amount->toBe(2)->note->toBe('a');
});
