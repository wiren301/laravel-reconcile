<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Exceptions\CannotMerge;

/**
 * What ModelMerge::toArray() gave, checked on its way back in. The picks are checked against the plan.
 *
 * @internal
 */
final readonly class MergeData
{
    /**
     * @param  class-string<Model>  $class
     * @param  array<array-key, mixed>  $picks
     */
    private function __construct(
        public string $class,
        public string $connection,
        public int|string $keep,
        public int|string $other,
        public string $fingerprint,
        public array $picks,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function read(array $data, Container $container): self
    {
        $class = $data['class'] ?? null;
        $connection = $data['connection'] ?? null;
        $keep = $data['keep'] ?? null;
        $other = $data['other'] ?? null;
        $fingerprint = $data['fingerprint'] ?? null;
        $picks = $data['picks'] ?? null;

        if (! is_string($class)) {
            throw CannotMerge::unreadableEntry(null, 'class');
        }

        if (! is_a($class, Model::class, true) || ! $container->make(ModelDescriber::class)->supports($class)) {
            throw CannotMerge::notAModel($class);
        }

        // Laravel would read an empty name as the default connection.
        if (! is_string($connection) || $connection === '') {
            throw CannotMerge::unreadableEntry($class, 'connection');
        }

        if (! is_int($keep) && ! is_string($keep)) {
            throw CannotMerge::unreadableEntry($class, 'keep');
        }

        if (! is_int($other) && ! is_string($other)) {
            throw CannotMerge::unreadableEntry($class, 'other');
        }

        if (! is_string($fingerprint)) {
            throw CannotMerge::unreadableEntry($class, 'fingerprint');
        }

        if (! is_array($picks)) {
            throw CannotMerge::unreadableEntry($class, 'picks');
        }

        if (! self::isConnection($connection, $container)) {
            throw CannotMerge::unknownConnection($class, $keep, $other, $connection);
        }

        $model = (new $class)->setConnection($connection);

        foreach (['keep' => $keep, 'other' => $other] as $entry => $key) {
            if (! self::fitsKeyColumn($model, $key, $container->make(SchemaCache::class))) {
                throw CannotMerge::impossibleKey($class, $entry);
            }
        }

        return new self($class, $connection, $keep, $other, $fingerprint, $picks);
    }

    private static function fitsKeyColumn(Model $model, int|string $key, SchemaCache $schema): bool
    {
        foreach ($schema->columns($schema->connectionName($model), $model->getTable()) as $column) {
            if ($column['name'] === $model->getKeyName()) {
                return KeyTypes::accepts($column['type_name'], $column['type'], $key);
            }
        }

        return true;
    }

    /**
     * Looked up here because Laravel takes a dot in the name for a path in the config, and fails on what it finds.
     */
    private static function isConnection(string $name, Container $container): bool
    {
        $configured = $container->make(Repository::class)->get('database.connections');

        return isset($container->make(DatabaseManager::class)->getConnections()[$name])
            || (is_array($configured) && is_array($configured[ConnectionName::withoutSuffix($name)] ?? null));
    }
}
