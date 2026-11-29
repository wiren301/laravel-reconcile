<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;

final class SchemaCache
{
    /** @var array<string, list<array{name: string, type: string, type_name: string, collation: string|null, nullable: bool, default: mixed, auto_increment: bool, comment: string|null, generation: array{type: string, expression: string|null}|null}>> */
    private array $columns = [];

    /** @var array<string, list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>> */
    private array $indexes = [];

    /** @var array<string, list<array{name: string|null, columns: list<string>, foreign_schema: string|null, foreign_table: string, foreign_columns: list<string>, on_update: string|null, on_delete: string|null}>> */
    private array $foreignKeys = [];

    /** @var array<string, list<array{table: string, columns: list<string>, foreign_columns: list<string>, on_delete: string}>> */
    private array $referencing = [];

    public function __construct(private readonly DatabaseManager $database) {}

    /**
     * @return list<array{name: string, type: string, type_name: string, collation: string|null, nullable: bool, default: mixed, auto_increment: bool, comment: string|null, generation: array{type: string, expression: string|null}|null}>
     */
    public function columns(string $connection, string $table): array
    {
        return $this->columns[$connection.'.'.$table] ??= $this->schema($connection)->getColumns($table);
    }

    /**
     * @return list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>
     */
    public function indexes(string $connection, string $table): array
    {
        return $this->indexes[$connection.'.'.$table] ??= $this->schema($connection)->getIndexes($table);
    }

    /**
     * @return list<array{name: string|null, columns: list<string>, foreign_schema: string|null, foreign_table: string, foreign_columns: list<string>, on_update: string|null, on_delete: string|null}>
     */
    public function foreignKeys(string $connection, string $table): array
    {
        return $this->foreignKeys[$connection.'.'.$table] ??= $this->schema($connection)->getForeignKeys($table);
    }

    /**
     * @return list<array{table: string, columns: list<string>, foreign_columns: list<string>, on_delete: string}>
     */
    public function referencing(string $connection, string $table): array
    {
        if (isset($this->referencing[$connection.'.'.$table])) {
            return $this->referencing[$connection.'.'.$table];
        }

        $found = [];

        foreach ($this->schema($connection)->getTables() as $other) {
            $name = $other['name'];

            foreach ($this->foreignKeys($connection, $name) as $key) {
                if ($key['foreign_table'] !== $table) {
                    continue;
                }

                $found[] = [
                    'table' => $name,
                    'columns' => $key['columns'],
                    'foreign_columns' => $key['foreign_columns'],
                    'on_delete' => $key['on_delete'] ?? 'no action',
                ];
            }
        }

        return $this->referencing[$connection.'.'.$table] = $found;
    }

    public function connectionName(Model $model): string
    {
        return $model->getConnectionName() ?? $this->database->getDefaultConnection();
    }

    private function schema(string $connection): Builder
    {
        return $this->database->connection($connection)->getSchemaBuilder();
    }
}
