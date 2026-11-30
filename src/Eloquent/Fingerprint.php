<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Core\Sameness;
use IonDonos\Reconcile\Core\Snapshot;

/**
 * Tells whether the stored records still are what a plan was made from.
 */
final readonly class Fingerprint
{
    public function __construct(private ModelDescriber $describer, private Sameness $sameness) {}

    public function of(Model $keep, Snapshot $keepSnapshot, Model $other, Snapshot $otherSnapshot): string
    {
        return hash('sha256', json_encode([
            $keep::class,
            $this->record($keep, $keepSnapshot),
            $this->record($other, $otherSnapshot),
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
            'values' => array_map($this->bytes(...), $this->describer->rawValues($model)),
            'rows' => $rows,
        ];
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
