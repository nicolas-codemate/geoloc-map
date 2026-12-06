<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsMiddleware]
final readonly class SqliteForeignKeysMiddleware implements Middleware
{
    public function __construct(
        #[Autowire(env: 'bool:GEOLOC_SCHEMA_MIGRATION')]
        private bool $schemaMigrationRunning,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        // SQLite cascades deletes on DROP TABLE and DBAL rebuilds a table for many ALTERs,
        // so the entrypoint runs the migrations with GEOLOC_SCHEMA_MIGRATION set.
        if ($this->schemaMigrationRunning) {
            return $driver;
        }

        return new class ($driver) extends AbstractDriverMiddleware {
            /**
             * {@inheritDoc}
             */
            public function connect(
                #[SensitiveParameter]
                array $params,
            ): Connection {
                $connection = parent::connect($params);

                $connection->exec('PRAGMA foreign_keys = ON');

                return $connection;
            }
        };
    }
}
