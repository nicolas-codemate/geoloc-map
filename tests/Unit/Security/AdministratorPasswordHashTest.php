<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Enum\AdministratorPasswordHashOrigin;
use App\Exception\InvalidAdministratorPasswordHashException;
use App\Model\AdministratorPasswordHashValue;
use App\Repository\AdministratorPasswordRepository;
use App\Security\AdministratorPasswordHash;
use App\Service\ConfiguredStorageMode;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\SodiumPasswordHasher;

class AdministratorPasswordHashTest extends TestCase
{
    private const string ARGON2ID_HASH_FROM_ANOTHER_TOOL = '$argon2id$v=19$m=65536,t=3,p=4$MIIRqgvgQbgj220jfp0MPA$YfwJSVjtjSU0zzV/P3S9nnQ/USre2wvJMjfCIjrTQbg';

    private const string ARGON2ID_PARAMETERS = '$argon2id$v=19$m=65536,t=3,p=4$';

    /**
     * @return iterable<string, array{string}>
     */
    public static function recognizedHashProvider(): iterable
    {
        $bcryptHash = password_hash('administrator password', PASSWORD_BCRYPT, ['cost' => 4]);

        yield 'bcrypt $2y$' => [$bcryptHash];
        yield 'bcrypt $2b$' => [substr_replace($bcryptHash, '$2b$', 0, 4)];
        yield 'bcrypt $2a$' => [substr_replace($bcryptHash, '$2a$', 0, 4)];
        yield 'bcrypt with the highest cost' => [substr_replace($bcryptHash, '31', 4, 2)];
        yield 'argon2id from another tool' => [self::ARGON2ID_HASH_FROM_ANOTHER_TOOL];
        yield 'argon2id with a salt of 8 bytes and a hash of 16 bytes' => [self::ARGON2ID_PARAMETERS . str_repeat('A', 11) . '$' . str_repeat('A', 22)];

        if (SodiumPasswordHasher::isSupported()) {
            yield 'argon2id from the Symfony sodium hasher' => [(new SodiumPasswordHasher())->hash('administrator password')];
        }

        if (defined('PASSWORD_ARGON2I')) {
            yield 'argon2i' => [password_hash('administrator password', PASSWORD_ARGON2I, ['memory_cost' => 1024, 'time_cost' => 1])];
        }

        if (defined('PASSWORD_ARGON2ID')) {
            yield 'argon2id' => [password_hash('administrator password', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1])];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedHashProvider(): iterable
    {
        $bcryptHash = password_hash('administrator password', PASSWORD_BCRYPT, ['cost' => 4]);

        yield 'bcrypt prefix only' => ['$2y$13'];
        yield 'argon2id with its "$" segments read as variables' => ['=19=65536,t=4,p=1'];
        yield 'bcrypt with a truncated salt' => ['$2y$13.mnopqrstuvwxyz'];
        yield 'plain password' => ['plain-password'];
        yield 'argon2id cut after its parameters' => ['$argon2id$v=19$m=65536,t=4,p=1'];
        yield 'argon2id prefix followed by garbage' => ['$argon2id$garbage'];
        yield 'bcrypt followed by a new line' => [$bcryptHash . "\n"];
        yield 'bcrypt cost 00' => [substr_replace($bcryptHash, '00', 4, 2)];
        yield 'bcrypt cost 03' => [substr_replace($bcryptHash, '03', 4, 2)];
        yield 'bcrypt cost 32' => [substr_replace($bcryptHash, '32', 4, 2)];
        yield 'bcrypt cost 99' => [substr_replace($bcryptHash, '99', 4, 2)];
        yield 'argon2id with its last 10 characters cut' => [substr(self::ARGON2ID_HASH_FROM_ANOTHER_TOOL, 0, -10)];
        yield 'argon2id version 16' => [str_replace('$v=19$', '$v=16$', self::ARGON2ID_HASH_FROM_ANOTHER_TOOL)];
        yield 'argon2id with a salt of 7 bytes' => [self::ARGON2ID_PARAMETERS . str_repeat('A', 10) . '$' . str_repeat('A', 22)];
        yield 'argon2id with a hash of 15 bytes' => [self::ARGON2ID_PARAMETERS . str_repeat('A', 11) . '$' . str_repeat('A', 20)];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankHashProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
    }

    #[DataProvider('recognizedHashProvider')]
    public function testRecognizedHashIsConfiguredAndAccepted(string $recognizedHash): void
    {
        $administratorPasswordHash = $this->createAdministratorPasswordHash($recognizedHash);

        $this->assertEquals(new AdministratorPasswordHashValue($recognizedHash, AdministratorPasswordHashOrigin::EnvironmentVariable), $administratorPasswordHash->findHash());
        $this->assertSame($recognizedHash, $administratorPasswordHash->findRecognizedHash());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    #[DataProvider('malformedHashProvider')]
    public function testMalformedHashIsConfiguredButRefused(string $malformedHash): void
    {
        $administratorPasswordHash = $this->createAdministratorPasswordHash($malformedHash);

        $this->assertEquals(new AdministratorPasswordHashValue($malformedHash, AdministratorPasswordHashOrigin::EnvironmentVariable), $administratorPasswordHash->findHash());
        $this->assertNull($administratorPasswordHash->findRecognizedHash());

        $this->expectExceptionObject(InvalidAdministratorPasswordHashException::malformed());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    #[DataProvider('blankHashProvider')]
    public function testBlankHashIsNotConfiguredAndAccepted(string $blankHash): void
    {
        $administratorPasswordHash = $this->createAdministratorPasswordHash($blankHash);

        $this->assertNull($administratorPasswordHash->findHash());
        $this->assertNull($administratorPasswordHash->findRecognizedHash());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    #[DataProvider('recognizedHashProvider')]
    public function testRecognizedStoredHashIsUsedWhenTheVariableIsBlank(string $recognizedHash): void
    {
        $administratorPasswordHash = $this->createAdministratorPasswordHash('  ', $recognizedHash);

        $this->assertEquals(new AdministratorPasswordHashValue($recognizedHash, AdministratorPasswordHashOrigin::Database), $administratorPasswordHash->findHash());
        $this->assertSame($recognizedHash, $administratorPasswordHash->findRecognizedHash());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    #[DataProvider('malformedHashProvider')]
    public function testMalformedStoredHashIsRefusedWithTheTableNameAndWithoutQuotingIt(string $malformedHash): void
    {
        $administratorPasswordHash = $this->createAdministratorPasswordHash('', $malformedHash);

        $this->assertEquals(new AdministratorPasswordHashValue($malformedHash, AdministratorPasswordHashOrigin::Database), $administratorPasswordHash->findHash());
        $this->assertNull($administratorPasswordHash->findRecognizedHash());

        try {
            $administratorPasswordHash->assertIsAbsentOrRecognized();
            $this->fail('A malformed stored hash must be refused.');
        } catch (InvalidAdministratorPasswordHashException $invalidHashException) {
            $this->assertStringContainsString('"administrator_password" table', $invalidHashException->getMessage());
            $this->assertStringNotContainsString('single quotes', $invalidHashException->getMessage());
            $this->assertStringNotContainsString(trim($malformedHash), $invalidHashException->getMessage());
        }
    }

    public function testNonBlankVariableWinsWithoutReadingTheStoredHash(): void
    {
        $environmentHash = password_hash('environment password', PASSWORD_BCRYPT, ['cost' => 4]);
        $administratorPasswordHash = new AdministratorPasswordHash(
            $environmentHash,
            new ConfiguredStorageMode('database'),
            self::failWhenTheStoredHashIsRead(...),
        );

        $this->assertEquals(new AdministratorPasswordHashValue($environmentHash, AdministratorPasswordHashOrigin::EnvironmentVariable), $administratorPasswordHash->findHash());
        $this->assertSame($environmentHash, $administratorPasswordHash->findRecognizedHash());
        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    public function testMalformedVariableIsRefusedEvenWithARecognizedStoredHash(): void
    {
        $storedHash = password_hash('stored password', PASSWORD_BCRYPT, ['cost' => 4]);
        $administratorPasswordHash = $this->createAdministratorPasswordHash('plain-password', $storedHash);

        $this->assertEquals(new AdministratorPasswordHashValue('plain-password', AdministratorPasswordHashOrigin::EnvironmentVariable), $administratorPasswordHash->findHash());
        $this->assertNull($administratorPasswordHash->findRecognizedHash());

        $this->expectExceptionObject(InvalidAdministratorPasswordHashException::malformed());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    public function testJsonModeNeverReadsTheStoredHash(): void
    {
        $administratorPasswordHash = new AdministratorPasswordHash(
            '',
            new ConfiguredStorageMode('json'),
            self::failWhenTheStoredHashIsRead(...),
        );

        $this->assertNull($administratorPasswordHash->findHash());
        $this->assertNull($administratorPasswordHash->findRecognizedHash());
        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    private function createAdministratorPasswordHash(string $environmentHash, ?string $storedHash = null): AdministratorPasswordHash
    {
        $administratorPasswordRepository = $this->createStub(AdministratorPasswordRepository::class);
        $administratorPasswordRepository->method('findStoredPasswordHash')->willReturn($storedHash);

        return new AdministratorPasswordHash(
            $environmentHash,
            new ConfiguredStorageMode('database'),
            static fn(): AdministratorPasswordRepository => $administratorPasswordRepository,
        );
    }

    private static function failWhenTheStoredHashIsRead(): never
    {
        throw new LogicException('The stored hash must not be read.');
    }
}
