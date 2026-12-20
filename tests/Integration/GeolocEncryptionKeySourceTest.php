<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\EncryptionKeyOrigin;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\GeolocEncryptionKey;
use App\Service\GeolocEncryptionKeySource;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class GeolocEncryptionKeySourceTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string KEY_IN_FILE = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string KEY_IN_VARIABLE = '6eq6rvLQDpPqXCmmDvLr53q-pAAaQzPvWjvaQacfKW4';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testDatabaseModeFindsTheKeyFileWhenTheVariableIsRemoved(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::KEY_IN_FILE . "\n");

        $geolocEncryptionKey = $this->findEncryptionKey();

        $this->assertEquals(new GeolocEncryptionKey(self::KEY_IN_FILE, EncryptionKeyOrigin::DataDirectoryFile), $geolocEncryptionKey);
    }

    public function testDatabaseModeFindsTheKeyFileWhenTheVariableIsBlank(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue('  ');
        $this->writeEncryptionKeyFile(self::KEY_IN_FILE);

        $geolocEncryptionKey = $this->findEncryptionKey();

        $this->assertEquals(new GeolocEncryptionKey(self::KEY_IN_FILE, EncryptionKeyOrigin::DataDirectoryFile), $geolocEncryptionKey);
    }

    public function testOnlyOneLineBreakIsRemovedFromTheEndOfTheKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::KEY_IN_FILE . "\n\n");

        $geolocEncryptionKey = $this->findEncryptionKey();

        $this->assertNotNull($geolocEncryptionKey);
        $this->assertSame(self::KEY_IN_FILE . "\n", $geolocEncryptionKey->encodedKey);
    }

    public function testNonBlankVariableWinsOverTheKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue(self::KEY_IN_VARIABLE);
        $this->writeEncryptionKeyFile(self::KEY_IN_FILE);

        $geolocEncryptionKey = $this->findEncryptionKey();

        $this->assertEquals(new GeolocEncryptionKey(self::KEY_IN_VARIABLE, EncryptionKeyOrigin::EnvironmentVariable), $geolocEncryptionKey);
    }

    public function testDatabaseModeFindsNoKeyWithoutVariableNorKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();

        $this->assertNull($this->findEncryptionKey());
    }

    public function testDatabaseModeRefusesAKeyFileThatCannotBeReadAndNamesIt(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        mkdir($this->getEncryptionKeyFilePath());

        $this->expectException(InvalidEncryptionKeyException::class);
        $this->expectExceptionMessage(sprintf('The key file "%s" cannot be read:', $this->getEncryptionKeyFilePath()));

        $this->findEncryptionKey();
    }

    public function testJsonModeNeverReadsTheKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->removeEncryptionKeyEnvironmentValue();
        mkdir($this->getEncryptionKeyFilePath());

        $this->assertNull($this->findEncryptionKey());
    }

    public function testJsonModeFindsTheVariable(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->replaceEncryptionKeyEnvironmentValue(self::KEY_IN_VARIABLE);

        $geolocEncryptionKey = $this->findEncryptionKey();

        $this->assertEquals(new GeolocEncryptionKey(self::KEY_IN_VARIABLE, EncryptionKeyOrigin::EnvironmentVariable), $geolocEncryptionKey);
    }

    private function findEncryptionKey(): ?GeolocEncryptionKey
    {
        self::bootKernel();
        $geolocEncryptionKeySource = static::getContainer()->get(GeolocEncryptionKeySource::class);
        $this->assertInstanceOf(GeolocEncryptionKeySource::class, $geolocEncryptionKeySource);

        return $geolocEncryptionKeySource->find();
    }
}
