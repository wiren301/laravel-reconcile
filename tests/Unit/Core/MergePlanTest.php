<?php

use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\Choice;
use IonDonos\Reconcile\Core\FillBlanks;
use IonDonos\Reconcile\Core\MergePlan;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\InvalidPick;

function plan(Snapshot $keep, Snapshot $other): MergePlan
{
    return MergePlan::make($keep, $other, diff($keep, $other), new FillBlanks, new Sameness);
}

it('fills blanks by default', function () {
    $plan = plan(customer(['email' => null, 'name' => 'Jan', 'address' => ['line' => 'Main 1', 'city' => null]]),
        customer(['email' => 'a@x.nl', 'name' => 'Piet', 'address' => ['line' => 'Main 1', 'city' => 'Gouda']]));
    expect($plan->picks())->toBe(['name' => 'keep', 'email' => 'take', 'address.city' => 'take']);
});

it('moves added items, keeps removed ones and leaves changes inside paired items', function () {
    $plan = plan(customer(['orders' => [['id' => 1, 'status' => 'a'], ['id' => 2, 'status' => 'b']]]),
        customer(['orders' => [['id' => 2, 'status' => 'c'], ['id' => 3, 'status' => 'd']]]));
    expect($plan->picks())->toBe(['orders[1]' => 'keep', 'orders[2].status' => 'keep', 'orders[3]' => 'take']);
});

it('refuses a pick the change kind does not allow', function (string $path, Choice $choice) {
    plan(customer(['email' => 'a', 'orders' => [['id' => 1, 'status' => 'a']]]), customer(['email' => 'b', 'orders' => [['id' => 2, 'status' => 'a']]]))
        ->pick($path, $choice);
})->with([['email', Choice::Leave], ['orders[1]', Choice::Take], ['orders[2]', Choice::Keep], ['email', Choice::Delete], ['nope', Choice::Take]])
    ->throws(InvalidPick::class);

it('takes a side even when its value is empty', function () {
    $plan = plan(customer(['email' => 'a@x.nl']), customer(['email' => null]))->pick('email', Choice::Take);
    expect($plan->taken()->find('email')?->new)->toBeNull()->and($plan->taken()->count())->toBe(1);
});

it('serialises picks and reads them back', function () {
    $plan = plan(customer(['email' => null]), customer(['email' => 'a@x.nl']))->pick('email', Choice::Keep);
    expect($plan->withPicks($plan->picks())->picks())->toBe($plan->picks())
        ->and(fn () => $plan->withPicks(['email' => 'steal']))->toThrow(InvalidPick::class, 'email');
});

it('leaves the original plan unchanged when picking', function () {
    $plan = plan(customer(['email' => null]), customer(['email' => 'a@x.nl']));
    $plan->pick('email', Choice::Keep);
    expect($plan->choice('email'))->toBe(Choice::Take);
});

it('changes only the given paths with withPicks and decides per change with pickUsing', function () {
    $plan = plan(customer(['email' => null, 'name' => 'Jan']), customer(['email' => 'a@x.nl', 'name' => 'Piet']));
    expect($plan->withPicks(['name' => 'take'])->picks())->toBe(['name' => 'take', 'email' => 'take'])
        ->and($plan->pickUsing(fn ($change) => Choice::Keep)->left()->count())->toBe(2);
});

it('asks a function only about changes that leave something to choose', function () {
    $plan = plan(customer(['orders' => [['id' => 1, 'status' => 'a'], ['id' => 2, 'status' => 'b']]]), customer(['orders' => [['id' => 2, 'status' => 'c'], ['id' => 3, 'status' => 'd']]]));
    $asked = [];
    $picked = $plan->pickUsing(function (Change $change) use (&$asked): Choice {
        $asked[] = $change->path();

        return Choice::Take;
    });
    expect($asked)->toBe(['orders[2].status', 'orders[3]'])
        ->and($picked->picks())->toBe(['orders[1]' => 'keep', 'orders[2].status' => 'take', 'orders[3]' => 'take']);
});

it('refuses a pick from outside that is no choice at all, naming its path', function (mixed $value) {
    $plan = plan(customer(['email' => null]), customer(['email' => 'a@x.nl']));
    expect(fn () => $plan->withPicks(['email' => $value]))->toThrow(InvalidPick::class, 'Invalid pick at email: unknown choice.');
})->with([
    'unknown' => 'steal', 'empty' => '', 'null' => null, 'number' => 1, 'yes' => true, 'list' => [['keep']], 'choice' => Choice::Keep, 'object' => new stdClass,
]);

it('refuses picks given as a list', function () {
    $plan = plan(customer(['email' => null]), customer(['email' => 'a@x.nl']));
    expect(fn () => $plan->withPicks(['keep']))->toThrow(InvalidPick::class, 'Invalid pick at 0: no such change.');
});
