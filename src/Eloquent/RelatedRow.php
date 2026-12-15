<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\FloatText;
use IonDonos\Reconcile\Core\ItemKey;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\CannotDescribe;

/**
 * A row of the other record in a named relation, with the kept record's row it pairs with.
 *
 * @internal
 */
final readonly class RelatedRow
{
    private const NAMED = 5;

    /**
     * @param  Snapshot|null  $kept  null when the row doesn't pair
     */
    private function __construct(
        public string $relation,
        public string $path,
        public string $key,
        public Snapshot $other,
        public ?Snapshot $kept,
    ) {}

    /**
     * Every row of the other record, per relation in naming order.
     *
     * @return list<self>
     */
    public static function between(Snapshot $keep, Snapshot $other, Sameness $sameness): array
    {
        $kept = [];

        foreach (self::keyed($keep, $sameness) as $relation => $rows) {
            foreach ($rows as [$key, $snapshot]) {
                $kept[$relation][$key->id()] = $snapshot;
            }
        }

        $related = [];

        foreach (self::keyed($other, $sameness) as $relation => $rows) {
            $isList = is_array($other->value($relation));
            $single = $keep->value($relation);

            foreach ($rows as [$key, $snapshot]) {
                $related[] = new self(
                    $relation,
                    Change::render($isList ? [$relation, $key] : [$relation]),
                    $key->label(),
                    $snapshot,
                    // Two has-ones pair whatever their keys are.
                    $single instanceof Snapshot ? $single : $kept[$relation][$key->id()] ?? null,
                );
            }
        }

        return $related;
    }

    /**
     * A record's rows per named relation, each with its key. A has-one's row goes by its own primary key.
     *
     * @return array<string, list<array{ItemKey, Snapshot}>>
     */
    public static function keyed(Snapshot $record, Sameness $sameness): array
    {
        $keyed = [];

        foreach ($record->shape->fields as $field) {
            if ($field->shape === null) {
                continue;
            }

            $value = $record->value($field->name);
            $keyed[$field->name] = [];

            foreach (is_array($value) ? $value : [$value] as $row) {
                if ($row instanceof Snapshot) {
                    $keyed[$field->name][] = [
                        $field->type === FieldType::RecordList
                            ? $sameness->itemKey($field->shape, $row, $record->shape->name, $field->name)
                            : self::ownKey($row, $record->shape->name, $field->name),
                        $row,
                    ];
                }
            }
        }

        return $keyed;
    }

    /**
     * @param  list<self>  $rows
     * @return array<string, array<array-key, self>> by stored key
     */
    public static function byRelation(array $rows): array
    {
        $byRelation = [];

        foreach ($rows as $row) {
            $byRelation[$row->relation][$row->storedKey()] = $row;
        }

        return $byRelation;
    }

    /**
     * The first few rows, for a message.
     *
     * @param  array<array-key, self>  $rows
     */
    public static function names(array $rows): string
    {
        $names = array_map(fn (self $row): string => $row->name(), array_slice($rows, 0, self::NAMED));

        return implode(', ', $names).(count($rows) > self::NAMED ? ' and more' : '');
    }

    /**
     * What tells the row apart in its table, whatever the relation pairs on: its primary key, or in a pivot table the
     * key of the related record.
     */
    public function storedKey(): string
    {
        $key = $this->other->source instanceof Model
            ? ModelDescriber::keyOf($this->other->source)
            : $this->other->value($this->other->shape->key[0] ?? '');

        // A pivot's cast can turn its key into an object, such as an enum.
        return is_scalar($key) ? self::text($key) : $this->key;
    }

    /**
     * What a message calls the row. The path of a row that pairs on columns is made of the values in them.
     */
    public function name(): string
    {
        return $this->key === $this->storedKey() ? $this->path : sprintf('row %s of %s', $this->storedKey(), $this->relation);
    }

    /**
     * Why a row that doesn't move is left behind.
     */
    public function reason(): string
    {
        return $this->kept === null ? 'picked' : 'paired';
    }

    /**
     * Whether deleting the row leaves it in its table, with its foreign key. A pivot row is deleted by query.
     */
    public function isSoftDeleted(): bool
    {
        return $this->other->source !== null && method_exists($this->other->source, 'getDeletedAtColumn');
    }

    /**
     * A key from the database as storedKey() gives it.
     */
    public static function text(mixed $key): string
    {
        return is_float($key) ? FloatText::of($key) : (is_scalar($key) ? (string) $key : '');
    }

    public static function isInside(Change $change): bool
    {
        return count($change->segments) > 1 && is_string($change->segments[count($change->segments) - 1]);
    }

    private static function ownKey(Snapshot $row, string $class, string $relation): ItemKey
    {
        $key = $row->source instanceof Model ? ModelDescriber::keyOf($row->source) : null;

        return new ItemKey([$key ?? throw CannotDescribe::field($class, $relation, 'its row has no key')]);
    }
}
