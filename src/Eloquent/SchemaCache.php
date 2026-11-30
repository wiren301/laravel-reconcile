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

    /** @var array<string, string|null> */
    private array $defaultSchemas = [];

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
     * Every foreign key that points at the table, from any schema. A table outside the default schema comes with its
     * schema in front. A table that the connection can't name, because it lacks the connection's prefix, is left out.
     *
     * @return list<array{table: string, columns: list<string>, foreign_columns: list<string>, on_delete: string}>
     */
    public function referencing(string $connection, string $table): array
    {
        return $this->referencing[$connection.'.'.$table] ??= $this->findReferencing($connection, $table);
    }

    /**
     * Whether two table names, each with or without a schema, are the same table on this connection.
     */
    public function isSameTable(string $connection, string $a, string $b): bool
    {
        // SQLite, and MySQL on some systems, don't tell names apart by case and report them in either one.
        return strcasecmp($this->qualified($connection, $a), $this->qualified($connection, $b)) === 0;
    }

    public function connectionName(Model $model): string
    {
        return $model->getConnectionName() ?? $this->database->getDefaultConnection();
    }

    public function isSameConnection(Model $a, Model $b): bool
    {
        return ConnectionName::withoutSuffix($this->connectionName($a)) === ConnectionName::withoutSuffix($this->connectionName($b));
    }

    /**
     * @return list<array{table: string, columns: list<string>, foreign_columns: list<string>, on_delete: string}>
     */
    private function findReferencing(string $connection, string $table): array
    {
        $found = [];

        foreach ($this->schema($connection)->getTables() as $row) {
            $child = $this->reference($connection, $row['schema'], $row['name']);

            if ($child === null) {
                continue;
            }

            foreach ($this->foreignKeys($connection, $child) as $key) {
                $parent = $this->reference($connection, $key['foreign_schema'] ?? $row['schema'], $key['foreign_table']);

                if ($parent !== null && $this->isSameTable($connection, $parent, $table)) {
                    $found[] = [
                        'table' => $row['schema'] === $this->defaultSchema($connection) ? $this->withoutSchema($child) : $child,
                        'columns' => $key['columns'],
                        // SQLite names no column when the key was declared without one; it then means the primary key.
                        'foreign_columns' => $key['foreign_columns'] === [''] ? $this->primaryKey($connection, $table) : $key['foreign_columns'],
                        'on_delete' => $key['on_delete'] ?? 'no action',
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * A table from the database under the name Laravel reaches it by, without the prefix it adds itself.
     */
    private function reference(string $connection, ?string $schema, string $name): ?string
    {
        $prefix = $this->database->connection($connection)->getTablePrefix();

        // Laravel reads a dot as the end of a schema's name.
        if (! str_starts_with($name, $prefix) || str_contains($name, '.')) {
            return null;
        }

        return ($schema === null ? '' : $schema.'.').substr($name, strlen($prefix));
    }

    private function qualified(string $connection, string $table): string
    {
        $schema = $this->defaultSchema($connection);

        return str_contains($table, '.') || $schema === null ? $table : $schema.'.'.$table;
    }

    private function withoutSchema(string $table): string
    {
        return substr($table, (int) strrpos('.'.$table, '.'));
    }

    /**
     * The schema the database itself looks in for a bare name, which is where Laravel reads a table's columns and
     * indexes. getCurrentSchemaName() gives the first one in the config, even when that schema doesn't exist.
     */
    private function defaultSchema(string $connection): ?string
    {
        if (! array_key_exists($connection, $this->defaultSchemas)) {
            $default = array_filter($this->schema($connection)->getSchemas(), fn (array $schema): bool => $schema['default']);
            $this->defaultSchemas[$connection] = array_values($default)[0]['name'] ?? null;
        }

        return $this->defaultSchemas[$connection];
    }

    /**
     * @return list<string>
     */
    private function primaryKey(string $connection, string $table): array
    {
        foreach ($this->indexes($connection, $table) as $index) {
            if ($index['primary']) {
                return $index['columns'];
            }
        }

        return [];
    }

    private function schema(string $connection): Builder
    {
        return $this->database->connection($connection)->getSchemaBuilder();
    }
}
