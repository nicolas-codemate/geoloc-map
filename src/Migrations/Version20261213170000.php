<?php

declare(strict_types=1);

namespace App\Migrations;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use RuntimeException;

final class Version20261213170000 extends AbstractMigration
{
    private const string STORED_DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    public function getDescription(): string
    {
        return 'Store the manual closure of the maps in UTC';
    }

    public function up(Schema $schema): void
    {
        $this->convertStoredClosures(new DateTimeZone(date_default_timezone_get()), new DateTimeZone('UTC'));
    }

    public function down(Schema $schema): void
    {
        $this->convertStoredClosures(new DateTimeZone('UTC'), new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * The default zone is the one the closure columns were written and read in, so each closure keeps its instant.
     */
    private function convertStoredClosures(DateTimeZone $storedZone, DateTimeZone $targetZone): void
    {
        // During a dry run, the closure columns are not added yet when the base predates them, nor the table on an empty base.
        if (!$this->closureColumnsExist()) {
            return;
        }

        $rows = $this->connection->fetchAllAssociative('SELECT id, manual_closure_started_at, manual_closure_reopens_at FROM map_definition WHERE manual_closure_started_at IS NOT NULL');

        foreach ($rows as $row) {
            $this->addSql(
                'UPDATE map_definition SET manual_closure_started_at = ? WHERE id = ?',
                [$this->convertStoredWallClockTime($row['manual_closure_started_at'], $storedZone, $targetZone), (int) $row['id']],
                [ParameterType::STRING, ParameterType::INTEGER],
            );

            if (null === $row['manual_closure_reopens_at']) {
                continue;
            }

            $this->addSql(
                'UPDATE map_definition SET manual_closure_reopens_at = ? WHERE id = ?',
                [$this->convertStoredWallClockTime($row['manual_closure_reopens_at'], $storedZone, $targetZone), (int) $row['id']],
                [ParameterType::STRING, ParameterType::INTEGER],
            );
        }
    }

    private function closureColumnsExist(): bool
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['map_definition'])) {
            return false;
        }

        $mapDefinitionTable = $schemaManager->introspectTable('map_definition');

        return $mapDefinitionTable->hasColumn('manual_closure_started_at') && $mapDefinitionTable->hasColumn('manual_closure_reopens_at');
    }

    private function convertStoredWallClockTime(string $storedValue, DateTimeZone $storedZone, DateTimeZone $targetZone): string
    {
        $storedDateTime = DateTimeImmutable::createFromFormat(self::STORED_DATE_TIME_FORMAT, $storedValue, $storedZone);
        if (false === $storedDateTime) {
            throw new RuntimeException(sprintf('The stored closure date "%s" cannot be read.', $storedValue));
        }

        return $storedDateTime->setTimezone($targetZone)->format(self::STORED_DATE_TIME_FORMAT);
    }
}
