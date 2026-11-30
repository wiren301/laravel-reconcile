<?php

namespace IonDonos\Reconcile\Eloquent;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use IonDonos\Reconcile\Exceptions\CannotMerge;

/**
 * What ModelMerge::toArray() gave, checked on its way back in. The picks are checked against the plan.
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
            throw CannotMerge::unreadableEntry('class');
        }

        if (! is_a($class, Model::class, true) || ! $container->make(ModelDescriber::class)->supports($class)) {
            throw CannotMerge::notAModel($class);
        }

        // Laravel would read an empty name as the default connection.
        if (! is_string($connection) || $connection === '') {
            throw CannotMerge::unreadableEntry('connection');
        }

        if (! is_int($keep) && ! is_string($keep)) {
            throw CannotMerge::unreadableEntry('keep');
        }

        if (! is_int($other) && ! is_string($other)) {
            throw CannotMerge::unreadableEntry('other');
        }

        if (! is_string($fingerprint)) {
            throw CannotMerge::unreadableEntry('fingerprint');
        }

        if (! is_array($picks)) {
            throw CannotMerge::unreadableEntry('picks');
        }

        if (! self::isConnection($connection, $container)) {
            throw CannotMerge::unknownConnection($class, $keep, $other, $connection);
        }

        return new self($class, $connection, $keep, $other, $fingerprint, $picks);
    }

    /**
     * Looked up here because Laravel takes a dot in the name for a path in the config, and fails on what it finds.
     */
    private static function isConnection(string $name, Container $container): bool
    {
        $configured = $container->make(Repository::class)->get('database.connections');
        $base = preg_replace('/::(read|write|direct)$/', '', $name);

        return isset($container->make(DatabaseManager::class)->getConnections()[$name])
            || (is_array($configured) && is_array($configured[$base] ?? null));
    }
}
