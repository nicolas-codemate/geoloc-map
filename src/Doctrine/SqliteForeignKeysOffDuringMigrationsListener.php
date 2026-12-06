<?php

declare(strict_types=1);

namespace App\Doctrine;

use Closure;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * SQLite cascades deletes on DROP TABLE and DBAL rebuilds a table for many ALTER TABLE, so the migrations
 * run with foreign keys off. The PRAGMA is ignored inside a transaction, and the migrations open one
 * before their own events fire: it is set here, before the command runs.
 */
final readonly class SqliteForeignKeysOffDuringMigrationsListener
{
    private const string MIGRATIONS_COMMAND_PREFIX = 'doctrine:migrations:';

    /**
     * @param Closure(): Connection $defaultConnectionProvider
     */
    public function __construct(
        #[AutowireServiceClosure('doctrine.dbal.default_connection')]
        private Closure $defaultConnectionProvider,
    ) {
    }

    #[AsEventListener(ConsoleEvents::COMMAND)]
    public function turnForeignKeysOffBeforeMigrations(ConsoleCommandEvent $event): void
    {
        if (!$this->isMigrationsCommand($event->getCommand())) {
            return;
        }

        ($this->defaultConnectionProvider)()->executeStatement('PRAGMA foreign_keys = OFF');
    }

    #[AsEventListener(ConsoleEvents::TERMINATE)]
    public function turnForeignKeysBackOnAfterMigrations(ConsoleTerminateEvent $event): void
    {
        if (!$this->isMigrationsCommand($event->getCommand())) {
            return;
        }

        $defaultConnection = ($this->defaultConnectionProvider)();
        if ($defaultConnection->isConnected()) {
            $defaultConnection->executeStatement('PRAGMA foreign_keys = ON');
        }
    }

    private function isMigrationsCommand(?Command $command): bool
    {
        return str_starts_with($command?->getName() ?? '', self::MIGRATIONS_COMMAND_PREFIX);
    }
}
