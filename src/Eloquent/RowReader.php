<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Database\Eloquent\Builder as ModelBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use IonDonos\Reconcile\Exceptions\CannotDescribe;
use stdClass;

/**
 * Reads rows by naming every column of their table. `select *` leaves out the invisible columns of MySQL, and a column
 * that a record was read without would look empty.
 *
 * @internal
 */
final readonly class RowReader
{
    public function __construct(private SchemaCache $schema) {}

    /**
     * @param  ModelBuilder<Model>  $query
     * @return list<Model>
     */
    public function models(ModelBuilder $query): array
    {
        return array_values($query->hydrate($this->rows($query->toBase(), $query->getModel()))->all());
    }

    /**
     * @param  Model  $model  of the class, the table and the connection of the rows
     * @return list<stdClass>
     */
    public function rows(Builder $query, Model $model): array
    {
        $columns = array_column($this->schema->columns($this->schema->connectionName($model), $model->getTable()), 'name');

        if ($columns === []) {
            throw CannotDescribe::class($model::class, sprintf('the database names no columns for %s', $model->getTable()));
        }

        $rows = array_values($query->get(array_map(fn (string $column): ExactColumn => new ExactColumn($column), $columns))->all());

        foreach ($rows as $row) {
            foreach (array_diff($columns, array_keys(get_object_vars($row))) as $missing) {
                throw CannotDescribe::field($model::class, $missing, sprintf('%s was read without it', $model->getTable()));
            }
        }

        return $rows;
    }
}
