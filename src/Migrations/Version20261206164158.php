<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Service\GeolocEncryptionKeySource;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

final class Version20261206164158 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Encrypt the query parameters of geolocated objects';
    }

    public function up(Schema $schema): void
    {
        $plaintextQueryParametersByObjectId = $this->fetchPlaintextQueryParametersByObjectId();

        $this->addSql('CREATE TEMPORARY TABLE __temp__geolocated_object_definition AS SELECT id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id FROM geolocated_object_definition');
        $this->addSql('DROP TABLE geolocated_object_definition');
        $this->addSql('CREATE TABLE geolocated_object_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, name VARCHAR(255) NOT NULL, url CLOB DEFAULT NULL, query_parameters BLOB DEFAULT NULL, latitude_json_path VARCHAR(255) DEFAULT NULL, longitude_json_path VARCHAR(255) DEFAULT NULL, sandbox_enabled BOOLEAN NOT NULL, map_definition_id INTEGER NOT NULL, CONSTRAINT FK_C70DA0BC963453E3 FOREIGN KEY (map_definition_id) REFERENCES map_definition (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO geolocated_object_definition (id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id) SELECT id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id FROM __temp__geolocated_object_definition');
        $this->addSql('DROP TABLE __temp__geolocated_object_definition');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3 ON geolocated_object_definition (map_definition_id)');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3462CE4F5 ON geolocated_object_definition (map_definition_id, position)');

        // Encrypted here rather than in postUp(), which also runs during a dry run and would then write to the base.
        foreach ($plaintextQueryParametersByObjectId as $objectId => $plaintextQueryParameters) {
            $queryParameters = json_decode($plaintextQueryParameters, true, flags: JSON_THROW_ON_ERROR);
            $encryptedQueryParameters = $this->encryptQueryParameters($queryParameters);

            $this->addSql(
                'UPDATE geolocated_object_definition SET query_parameters = ? WHERE id = ?',
                [$encryptedQueryParameters, $objectId],
                [ParameterType::BINARY, ParameterType::INTEGER],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Decrypting would write the API keys of the sources back in clear.');
    }

    /**
     * The message of the key management component would name its DSN option, not the setting the operator can change.
     */
    private function encryptQueryParameters(mixed $queryParameters): mixed
    {
        try {
            return $this->connection->convertToDatabaseValue($queryParameters, 'geoloc_encrypted_json');
        } catch (KeyManagementExceptionInterface) {
            throw new AbortMigration(sprintf(
                'The query parameters stored before encryption cannot be encrypted: the encryption key is missing or invalid. Set GEOLOC_ENCRYPTION_KEY, or write the key to the file "%s" of the data directory, then start again.',
                GeolocEncryptionKeySource::KEY_FILE_NAME,
            ));
        }
    }

    /**
     * @return array<int, string>
     */
    private function fetchPlaintextQueryParametersByObjectId(): array
    {
        // The table does not exist yet during a dry run on an empty base.
        if (!$this->connection->createSchemaManager()->tablesExist(['geolocated_object_definition'])) {
            return [];
        }

        /** @var array<int, string> $plaintextQueryParametersByObjectId */
        $plaintextQueryParametersByObjectId = $this->connection->fetchAllKeyValue(
            'SELECT id, query_parameters FROM geolocated_object_definition WHERE query_parameters IS NOT NULL',
        );

        return $plaintextQueryParametersByObjectId;
    }
}
