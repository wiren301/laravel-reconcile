<?php

use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\TypeDefaults;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use IonDonos\Reconcile\Tests\Fixtures\Status;
use IonDonos\Reconcile\Tests\Fixtures\Upper;

function f(FieldType $type, bool $nullable = true, array $rules = [], ?string $enum = null): Field
{
    return new Field('value', $type, $nullable, $rules, enum: $enum);
}

describe('Sameness', function () {
    it('compares by the type defaults', function (Field $field, mixed $a, mixed $b, bool $same) {
        expect((new Sameness)->same($field, $a, $b, 'Customer', 'value'))->toBe($same);
    })->with([
        'text trims Unicode spaces' => [f(FieldType::Text), "\u{00A0}Jan\t", 'Jan', true],
        'empty text is null when nullable' => [f(FieldType::Text), '', null, true],
        'blank text stays empty when not nullable' => [f(FieldType::Text, false), ' ', '', true],
        'text keeps its case' => [f(FieldType::Text), 'Jan', 'jan', false],
        'a whole number from digits' => [f(FieldType::Integer), 42, '42', true],
        'decimals by value' => [f(FieldType::Decimal), '10.50', '10.5', true],
        'a float and its decimal string' => [f(FieldType::Decimal), 10.5, '10.50', true],
        'a whole decimal' => [f(FieldType::Decimal), '1', '1.00', true],
        'minus zero' => [f(FieldType::Decimal), '-0', '0', true],
        'yes and true' => [f(FieldType::Boolean), 'YES', true, true],
        'no and zero' => [f(FieldType::Boolean), 'no', 0, true],
        'true and false differ' => [f(FieldType::Boolean), true, false, false],
        'an enum case and its value' => [f(FieldType::Enum, enum: Status::class), Status::Active, 'active', true],
        'the same moment in two zones' => [f(FieldType::DateTime), new DateTimeImmutable('2026-01-01 10:00:00+01:00'), new DateTimeImmutable('2026-01-01 09:00:00+00:00'), true],
        'microseconds count' => [f(FieldType::DateTime), '2026-01-01 10:00:00.000001', '2026-01-01 10:00:00', false],
        'json ignores object key order' => [f(FieldType::Json), '{"b":1,"a":2}', ['a' => 2, 'b' => 1], true],
        'json keeps list order' => [f(FieldType::Json), [1, 2], [2, 1], false],
    ]);

    it('refuses a value it cannot read, naming class, path and type but never the value', function (Field $field, mixed $value) {
        try {
            (new Sameness)->normalize($field, $value, 'Customer', 'orders[42].status');
            $this->fail('No exception');
        } catch (UnreadableValue $e) {
            expect($e->getMessage())->toContain('Customer')->toContain('orders[42].status')
                ->toContain(get_debug_type($value))->not->toContain('secret-ish');
        }
    })->with([
        [f(FieldType::Integer), 'secret-ish'],
        [f(FieldType::Integer), '1.0'],
        [f(FieldType::Integer), 1.5],
        [f(FieldType::Boolean), 'secret-ish'],
        [f(FieldType::Enum, enum: Status::class), 'secret-ish'],
        [f(FieldType::DateTime), 'secret-ish tomorrow'],
        [f(FieldType::DateTime), '2026-02-31'],
        [f(FieldType::Json), '{secret-ish'],
        [f(FieldType::Text), ['secret-ish']],
    ]);

    it('refuses null where the field may not be null', function () {
        (new Sameness)->normalize(f(FieldType::Text, false), null, 'Customer', 'name');
    })->throws(UnreadableValue::class, 'name');

    it('compares as given when a type default is off', function () {
        $sameness = new Sameness(TypeDefaults::fromArray(['text' => false]));
        expect($sameness->same(f(FieldType::Text), ' Jan', 'Jan', 'Customer', 'name'))->toBeFalse();
    });

    it('applies field rules after the type default, in order', function () {
        expect((new Sameness)->same(f(FieldType::Text, rules: [new Upper]), ' jan ', 'JAN', 'Customer', 'name'))->toBeTrue();
    });

    it('knows an empty value', function () {
        $sameness = new Sameness;
        expect($sameness->isEmpty(f(FieldType::Text), ''))->toBeTrue()
            ->and($sameness->isEmpty(f(FieldType::Text), null))->toBeTrue()
            ->and($sameness->isEmpty(f(FieldType::Integer), 0))->toBeFalse();
    });
});
