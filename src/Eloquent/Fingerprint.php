<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Snapshot;

/**
 * Tells whether the stored records still are what a plan was made from.
 *
 * @internal
 */
final readonly class Fingerprint
{
    public function __construct(private ModelDescriber $describer, private Sameness $sameness, private bool $isLocking = false) {}

    public function of(Model $keep, Snapshot $keepSnapshot, Model $other, Snapshot $otherSnapshot): string
    {
        return hash('sha256', json_encode([
            $keep::class,
            $this->bytes(ConnectionName::withoutSuffix($keep->getConnection()->getName() ?? '')),
            $this->record($keep, $keepSnapshot),
            $this->record($other, $otherSnapshot),
            $this->pairs($keepSnapshot, $otherSnapshot),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{key: string, values: array<string, string>, rows: array<string, list<string>>}
     */
    private function record(Model $model, Snapshot $snapshot): array
    {
        $rows = [];

        foreach (RelatedRow::keyed($snapshot, $this->sameness) as $relation => $keyed) {
            $keys = array_map(fn (array $row): string => $this->bytes($row[0]->id()), $keyed);
            sort($keys, SORT_STRING);
            $rows[$relation] = $keys;
        }

        return [
            'key' => $this->bytes(ModelDescriber::keyOf($model)),
            'values' => array_map($this->bytes(...), $this->describer->rawValues($model, $this->isLocking)),
            'rows' => $rows,
        ];
    }

    /**
     * The compared fields of both rows of every pair: the preview shows them. Other rows move as they are and count by their key.
     *
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    private function pairs(Snapshot $keep, Snapshot $other): array
    {
        $pairs = [];

        foreach (RelatedRow::between($keep, $other, $this->sameness) as $row) {
            if ($row->kept !== null) {
                $pairs[$this->bytes($row->path)] = [$this->fields($row->kept), $this->fields($row->other)];
            }
        }

        ksort($pairs, SORT_STRING);

        return $pairs;
    }

    /**
     * @return array<string, string>
     */
    private function fields(Snapshot $row): array
    {
        $fields = [];

        foreach ($row->shape->fields as $field) {
            // Not getAttributes(): after a read through a class cast that writes the cast back, encrypted anew each time.
            $fields[$field->name] = $this->bytes($row->source instanceof Model ? StoredValue::of($row->source, $field->name) : $row->value($field->name));
        }

        return $fields;
    }

    /**
     * Every stored value as text that JSON accepts, with its type and without losing a byte or a digit.
     */
    private function bytes(mixed $value): string
    {
        // PostgreSQL gives a binary column as a stream, which serialize() would turn into 0.
        if (is_resource($value)) {
            $bytes = stream_get_contents($value, offset: 0);
            rewind($value);
            $value = $bytes;
        }

        return base64_encode(serialize($value));
    }
}
