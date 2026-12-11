<?php

use IonDonos\Reconcile\Core\Field;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\Rule;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\TypeDefaults;
use IonDonos\Reconcile\Eloquent\RelatedRow;
use IonDonos\Reconcile\Exceptions\UnreadableValue;
use IonDonos\Reconcile\Tests\Fixtures\Priority;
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

describe('Sameness edge cases', function () {
    it('compares the same by value', function (Field $field, mixed $a, mixed $b, bool $same) {
        expect((new Sameness)->same($field, $a, $b, 'Customer', 'value'))->toBe($same);
    })->with([
        'a plus sign and leading zeros' => [f(FieldType::Decimal), '+007.100', '7.1', true],
        'minus zero with decimals' => [f(FieldType::Decimal), '-0.00', '0', true],
        'a bare fraction' => [f(FieldType::Decimal), '.5', '0.5', true],
        'a trailing point' => [f(FieldType::Decimal), '5.', '5', true],
        'a small float' => [f(FieldType::Decimal), 0.00001, '0.00001', true],
        'a small exponent string' => [f(FieldType::Decimal), '1e-7', '0.0000001', true],
        'a mantissa with a fraction' => [f(FieldType::Decimal), '1.5e3', '1500', true],
        'a huge float' => [f(FieldType::Decimal), 1.0E+25, '10000000000000000000000000', true],
        'a negative exponent string' => [f(FieldType::Decimal), '-2.5E+2', '-250', true],
        'a point inside the digits' => [f(FieldType::Decimal), '12.5e-1', '1.25', true],
        'an empty decimal is null' => [f(FieldType::Decimal), '', null, true],
        'an empty integer is null' => [f(FieldType::Integer), '', null, true],
        'a negative integer with zeros' => [f(FieldType::Integer), '-007', -7, true],
        'an int-backed enum from its raw value' => [f(FieldType::Enum, enum: Priority::class), '2', Priority::High, true],
        'an int-backed enum from an int' => [f(FieldType::Enum, enum: Priority::class), 1, Priority::Low, true],
        'a Unix timestamp' => [f(FieldType::DateTime), 1767261600, '2026-01-01 10:00:00', true],
        'a Z suffix' => [f(FieldType::DateTime), '2026-01-01T10:00:00Z', '2026-01-01 10:00:00', true],
        'an offset' => [f(FieldType::DateTime), '2026-01-01T11:00:00+01:00', '2026-01-01T10:00:00Z', true],
        'fractional seconds with an offset' => [f(FieldType::DateTime), '2026-01-01T11:00:00.5+01:00', '2026-01-01 10:00:00.500000', true],
        'the way PostgreSQL writes a zone' => [f(FieldType::DateTime), '2026-01-01 10:00:00+00', '2026-01-01T10:00:00Z', true],
        'the way PostgreSQL writes another zone' => [f(FieldType::DateTime), '2026-01-01 05:00:00-05', '2026-01-01 10:00:00+00', true],
        'the way PostgreSQL writes a zone with minutes' => [f(FieldType::DateTime), '2026-01-01 15:30:00+05:30', '2026-01-01 10:00:00+00', true],
        'the way PostgreSQL writes microseconds with a zone' => [f(FieldType::DateTime), '2026-01-01 15:30:00.5+05:30', '2026-01-01 10:00:00.500000+00', true],
        'microseconds count with a zone too' => [f(FieldType::DateTime), '2026-01-01 10:00:00.000001+00', '2026-01-01 10:00:00+00', false],
        'a bare date is midnight' => [f(FieldType::DateTime), '2026-01-01', '2026-01-01 00:00:00', true],
        'json from stdClass' => [f(FieldType::Json), (object) ['b' => 1, 'a' => 2], ['a' => 2, 'b' => 1], true],
        'json from ArrayObject' => [f(FieldType::Json), new ArrayObject(['b' => 1, 'a' => 2]), '{"a":2,"b":1}', true],
        'json from JsonSerializable' => [f(FieldType::Json), new class implements JsonSerializable
        {
            public function jsonSerialize(): array
            {
                return ['b' => 1, 'a' => 2];
            }
        }, ['a' => 2, 'b' => 1], true],
        'json sorts keys at depth' => [f(FieldType::Json), ['x' => ['b' => 1, 'a' => [['d' => 1, 'c' => 2]]]], '{"x":{"a":[{"c":2,"d":1}],"b":1}}', true],
    ]);

    it('skips rules for null', function () {
        $rule = new class implements Rule
        {
            public function normalize(mixed $value): mixed
            {
                throw new LogicException('called');
            }
        };

        expect((new Sameness)->normalize(f(FieldType::Text, rules: [$rule]), null, 'Customer', 'name'))->toBeNull()
            ->and((new Sameness)->normalize(f(FieldType::Text, rules: [$rule]), '  ', 'Customer', 'name'))->toBeNull();
    });

    it('refuses an integer that does not fit', function () {
        (new Sameness)->normalize(f(FieldType::Integer), '9223372036854775808', 'Customer', 'n');
    })->throws(UnreadableValue::class);

    it('counts null as empty even where it may not be null', function () {
        expect((new Sameness)->isEmpty(f(FieldType::Text, false), null))->toBeTrue();
    });

    it('reads every type default key', function (string $key, FieldType $type) {
        $off = TypeDefaults::fromArray([$key => false]);

        expect($off->enabledFor($type))->toBeFalse()
            ->and(TypeDefaults::fromArray([])->enabledFor($type))->toBeTrue();

        foreach (array_diff(['text', 'integer', 'decimal', 'boolean', 'enum', 'datetime', 'json'], [$key]) as $other) {
            expect(TypeDefaults::fromArray([$other => false])->enabledFor($type))->toBeTrue();
        }
    })->with([
        ['text', FieldType::Text],
        ['integer', FieldType::Integer],
        ['decimal', FieldType::Decimal],
        ['boolean', FieldType::Boolean],
        ['enum', FieldType::Enum],
        ['datetime', FieldType::DateTime],
        ['json', FieldType::Json],
    ]);
});

describe('floats, whatever the precision setting of PHP is', function () {
    beforeEach(function () {
        $this->precision = ini_get('precision');
    });

    afterEach(function () {
        ini_set('precision', $this->precision);
    });

    it('compares them with all their digits', function (string $precision, FieldType $type, float|string $a, float|string $b, bool $same) {
        ini_set('precision', $precision);
        expect((new Sameness)->same(f($type), $a, $b, 'Customer', 'score'))->toBe($same);
    })->with([['5'], ['14'], ['17'], ['-1']])->with(['decimal' => [FieldType::Decimal], 'text' => [FieldType::Text]])->with([
        'two that differ in the last digit' => [0.1 + 0.2, 0.3, false],
        'two large ones that differ' => [123456789012.34, 123456789012.35, false],
        'a float and its own text' => [0.1, '0.1', true],
        'a sum and its own text' => [0.1 + 0.2, '0.30000000000000004', true],
    ]);

    it('reads a long and a short one as the same number', function (string $precision) {
        ini_set('precision', $precision);
        expect((new Sameness)->normalize(f(FieldType::Decimal), 1.0E+25, 'Customer', 'score'))->toBe('1'.str_repeat('0', 25))
            ->and((new Sameness)->normalize(f(FieldType::Decimal), 1.5E-7, 'Customer', 'score'))->toBe('0.00000015')
            ->and((new Sameness)->normalize(f(FieldType::Decimal), 100000.0, 'Customer', 'score'))->toBe('100000')
            ->and(RelatedRow::text(123456789012.34))->toBe('123456789012.34');
    })->with([['5'], ['14'], ['17'], ['-1']]);
});
