<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Change;
use IonDonos\Reconcile\Core\FieldType;
use IonDonos\Reconcile\Core\ItemKey;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Snapshot;
use IonDonos\Reconcile\Exceptions\CannotDescribe;

/**
 * A row of the other record in a named relation, with the kept record's row it pairs with.
 */
final readonly class RelatedRow
{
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
                    (string) $key,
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
