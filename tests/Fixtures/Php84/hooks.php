<?php

namespace IonDonos\Reconcile\Tests\Fixtures\Php84;

use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;

final class ScaledInfo extends Data
{
    public function __construct(public string $name, public int $price { set => $value * 100; }) {}
}

final class HiddenScaledInfo extends Data
{
    public function __construct(public string $name, #[Hidden] public int $price { set => $value * 100; }) {}
}

final class DecoratedInfo extends Data
{
    public string $title = '' {
        get => "<{$this->title}>";
        set => trim($value, '<>').'!';
    }

    public function __construct(public string $name, public string $tag { get => "<{$this->tag}>"; }) {}
}

class SetOnceData
{
    public function __construct(public private(set) int $amount) {}
}

final class SetOnceChildData extends SetOnceData
{
    public function __construct(int $amount)
    {
        parent::__construct($amount);
    }
}

final class SetOnceHolder
{
    public function __construct(public SetOnceData $price) {}
}

final class SetOnceInfo extends Data
{
    public function __construct(public SetOnceParentInfo $price) {}
}

class SetOnceParentInfo extends Data
{
    public private(set) ?string $note = null;

    public function __construct(public int $amount) {}

    public function note(string $note): static
    {
        $this->note = $note;

        return $this;
    }
}

final class SetOnceChildInfo extends SetOnceParentInfo {}
