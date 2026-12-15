<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\Schema\Grammars\Grammar;
use Illuminate\Support\Arr;

/**
 * Tables go by the name Laravel reaches them by, with their schema in front when it isn't the default one. A table that
 * Laravel can't name goes by the name the database has for it, in double quotes: one without the connection's prefix, or
 * with a dot or " as " in its name.
 *
 * @phpstan-import-type Place from RelationLists
 *
 * @phpstan-type ForeignKey array{table: string, columns: list<string>, foreign_columns: list<string>, on_update: string, on_delete: string}
 *
 * @internal
 */
final class SchemaCache
{
    /** @var array<string, list<array{name: string, type: string, type_name: string, collation: string|null, nullable: bool, default: mixed, auto_increment: bool, comment: string|null, generation: array{type: string, expression: string|null}|null}>> */
    private array $columns = [];

    /** @var array<string, list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>> */
    private array $indexes = [];

    /** @var array<string, list<array{name: string|null, columns: list<string>, foreign_schema: string|null, foreign_table: string, foreign_columns: list<string>, on_update: string|null, on_delete: string|null}>> */
    private array $foreignKeys = [];

    /** @var array<string, list<ForeignKey>> */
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
        return $this->foreignKeys[$connection.'.'.$table] ??= $this->readForeignKeys($connection, $table);
    }

    /**
     * Every foreign key that points at the table, from any schema.
     *
     * @return list<ForeignKey>
     */
    public function referencing(string $connection, string $table): array
    {
        return $this->referencing[$connection.'.'.$table] ??= $this->findReferencing($connection, $table);
    }

    /**
     * A query on the rows of a table, where they were written.
     */
    public function rows(string $connection, string $table): QueryBuilder
    {
        return $this->database->connection($connection)
            ->table($this->isQuoted($table) ? new ExactTable(...$this->locate($connection, $table)) : $table)
            ->useWritePdo();
    }

    /**
     * Rows of a relation of a record, by the key they go by.
     *
     * @param  Place  $place
     * @param  list<string>  $keys
     */
    public function relatedRows(Model $record, array $place, array $keys): QueryBuilder
    {
        $query = $this->rows($this->connectionName($record), $place['table'])
            ->where($place['column'], '=', ModelDescriber::keyOf($record))
            ->whereIn($place['rowKey'], $keys);

        return $place['type'] === null ? $query : $query->where($place['type'], '=', $place['morphClass']);
    }

    public function isSameTable(string $connection, string $a, string $b): bool
    {
        return $this->isSameLocation($this->locate($connection, $a), $this->locate($connection, $b));
    }

    public function isTableOf(Model $model, string $table): bool
    {
        return $this->isSameTable($this->connectionName($model), $model->getTable(), $table);
    }

    public function connectionName(Model $model): string
    {
        return $model->getConnectionName() ?? $this->database->getDefaultConnection();
    }

    /**
     * @return list<ForeignKey>
     */
    private function findReferencing(string $connection, string $table): array
    {
        $target = $this->locate($connection, $table);
        $found = [];

        foreach ($this->schema($connection)->getTables() as $row) {
            $child = $this->nameOf($connection, $row['schema'], $row['name']);

            foreach ($this->foreignKeys($connection, $child) as $key) {
                if ($this->isSameLocation($target, [$key['foreign_schema'] ?? $row['schema'] ?? $this->defaultSchema($connection), $key['foreign_table']])) {
                    $found[] = [
                        'table' => $child,
                        'columns' => $this->asSpelled($key['columns'], $this->columnNames($connection, $child)),
                        // SQLite names no column when the key was declared without one; it then means the primary key.
                        'foreign_columns' => $key['foreign_columns'] === ['']
                            ? $this->primaryKey($connection, $table)
                            : $this->asSpelled($key['foreign_columns'], $this->columnNames($connection, $table)),
                        'on_update' => $key['on_update'] ?? 'no action',
                        'on_delete' => $key['on_delete'] ?? 'no action',
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{name: string|null, columns: list<string>, foreign_schema: string|null, foreign_table: string, foreign_columns: list<string>, on_update: string|null, on_delete: string|null}>
     */
    private function readForeignKeys(string $connection, string $table): array
    {
        if (! $this->isQuoted($table)) {
            return $this->schema($connection)->getForeignKeys($table);
        }

        return $this->database->connection($connection)->getPostProcessor()->processForeignKeys(
            $this->select($connection, $this->grammar($connection)->compileForeignKeys(...$this->locate($connection, $table))),
        );
    }

    /**
     * @return list<string>
     */
    private function columnNames(string $connection, string $table): array
    {
        if (! $this->isQuoted($table)) {
            return array_column($this->columns($connection, $table), 'name');
        }

        $rows = $this->select($connection, $this->grammar($connection)->compileColumns(...$this->locate($connection, $table)));

        return array_values(array_filter(array_column($rows, 'name'), is_string(...)));
    }

    /**
     * SQLite gives the column a foreign key points at the way the key spells it. Everything else goes by the spelling
     * of the table.
     *
     * @param  list<string>  $names
     * @param  list<string>  $columns  of the table
     * @return list<string>
     */
    private function asSpelled(array $names, array $columns): array
    {
        $spelled = array_combine(array_map(strtolower(...), $columns), $columns);

        return array_map(fn (string $name): string => in_array($name, $columns, true) ? $name : $spelled[strtolower($name)] ?? $name, $names);
    }

    /**
     * For a table in quotes: the schema builder would add the prefix to its name and split it on the dots.
     */
    private function grammar(string $connection): Grammar
    {
        $database = $this->database->connection($connection);
        $database->getSchemaBuilder();

        return $database->getSchemaGrammar();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function select(string $connection, string $query): array
    {
        $rows = [];

        foreach ($this->database->connection($connection)->cursor($query, [], false) as $row) {
            $rows[] = Arr::mapWithKeys(get_object_vars($row), fn (mixed $value, int|string $name): array => [(string) $name => $value]);
        }

        return $rows;
    }

    private function nameOf(string $connection, ?string $schema, string $table): string
    {
        $prefix = $this->database->connection($connection)->getTablePrefix();
        $schema = $schema === $this->defaultSchema($connection) ? '' : $schema ?? '';
        $hasName = str_starts_with($table, $prefix) && preg_match('/\.| as /i', $schema.$table) === 0;

        return ($schema === '' ? '' : $schema.'.').($hasName ? substr($table, strlen($prefix)) : '"'.$table.'"');
    }

    private function isQuoted(string $table): bool
    {
        return str_ends_with($table, '"');
    }

    /**
     * The schema and the name of a table as the database has them.
     *
     * @return array{string|null, string}
     */
    private function locate(string $connection, string $table): array
    {
        if ($this->isQuoted($table) && preg_match('/^(?:([^"]+)\.)?"(.+)"$/s', $table, $parts, PREG_UNMATCHED_AS_NULL) === 1) {
            return [$parts[1] ?? $this->defaultSchema($connection), (string) $parts[2]];
        }

        $dot = strrpos($table, '.');
        $prefix = $this->database->connection($connection)->getTablePrefix();

        return $dot === false
            ? [$this->defaultSchema($connection), $prefix.$table]
            : [substr($table, 0, $dot), $prefix.substr($table, $dot + 1)];
    }

    /**
     * @param  array{string|null, string}  $a
     * @param  array{string|null, string}  $b
     */
    private function isSameLocation(array $a, array $b): bool
    {
        // SQLite, and MySQL on some systems, don't tell names apart by case and report them in either one.
        return strcasecmp($a[0] ?? '', $b[0] ?? '') === 0 && strcasecmp($a[1], $b[1]) === 0;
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
