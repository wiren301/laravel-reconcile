<?php

namespace IonDonos\Reconcile\Log;

use DateTimeImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Keeps the history in a table of this package. Publish its migration with the tag reconcile-migrations.
 */
final readonly class TableChangeLog implements ChangeLog
{
    private const TABLE = 'reconcile_changes';

    /** @internal */
    public function __construct(private ConnectionResolverInterface $database) {}

    public function write(Model $record, LogEntry $entry): void
    {
        $this->table()->insert([
            'record_type' => $record->getMorphClass(),
            'record_id' => $this->keyOf($record),
            'event' => $entry->event->value,
            'old' => $this->encode($entry->old),
            'new' => $this->encode($entry->new),
            'merge' => $this->encode($entry->merge ?? []),
            'by_type' => $entry->by['type'] ?? null,
            'by_id' => $entry->by['id'] ?? null,
            'created_at' => $entry->at->format('Y-m-d H:i:s'),
        ]);
    }

    public function of(Model $record, ?int $limit = null): Collection
    {
        $query = $this->table()
            ->where('record_type', '=', $record->getMorphClass())
            ->where('record_id', '=', $this->keyOf($record))
            ->orderByDesc('id');

        return ($limit === null ? $query : $query->limit($limit))->get()->map($this->entry(...));
    }

    private function table(): Builder
    {
        return $this->database->connection()->table(self::TABLE);
    }

    private function entry(stdClass $row): LogEntry
    {
        $type = $this->text($row, 'by_type');

        return new LogEntry(
            LogEvent::from((string) $this->text($row, 'event')),
            $this->decode($row, 'old') ?? [],
            $this->decode($row, 'new') ?? [],
            new DateTimeImmutable((string) $this->text($row, 'created_at')),
            $type === null ? null : ['type' => $type, 'id' => $this->number((string) $this->text($row, 'by_id'))],
            $this->decode($row, 'merge'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function encode(array $values): ?string
    {
        return $values === [] ? null : json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decode(stdClass $row, string $column): ?array
    {
        $values = json_decode($this->text($row, $column) ?? 'null', true, flags: JSON_THROW_ON_ERROR);

        return is_array($values) ? $values : null;
    }

    private function text(stdClass $row, string $column): ?string
    {
        $value = $row->{$column};

        return is_scalar($value) ? (string) $value : null;
    }

    private function keyOf(Model $record): string
    {
        // A key can be an object, such as an enum or a Uuid.
        $key = LogValue::of($record->getKey());

        return is_scalar($key) ? (string) $key : '';
    }

    /**
     * The key of a user as it was: a number is stored as text.
     */
    private function number(string $id): int|string
    {
        return (string) (int) $id === $id ? (int) $id : $id;
    }
}
