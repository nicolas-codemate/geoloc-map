<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Exception\InvalidAdministratorPasswordHashException;
use App\Security\AdministratorPasswordHash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AdministratorPasswordHashTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function recognizedHashProvider(): iterable
    {
        $bcryptHash = password_hash('administrator password', PASSWORD_BCRYPT, ['cost' => 4]);

        yield 'bcrypt $2y$' => [$bcryptHash];
        yield 'bcrypt $2b$' => [substr_replace($bcryptHash, '$2b$', 0, 4)];
        yield 'bcrypt $2a$' => [substr_replace($bcryptHash, '$2a$', 0, 4)];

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
        yield 'bcrypt prefix only' => ['$2y$13'];
        yield 'argon2id with its "$" segments read as variables' => ['=19=65536,t=4,p=1'];
        yield 'bcrypt with a truncated salt' => ['$2y$13.mnopqrstuvwxyz'];
        yield 'plain password' => ['plain-password'];
        yield 'argon2id cut after its parameters' => ['$argon2id$v=19$m=65536,t=4,p=1'];
        yield 'argon2id prefix followed by garbage' => ['$argon2id$garbage'];
        yield 'bcrypt followed by a new line' => [password_hash('administrator password', PASSWORD_BCRYPT, ['cost' => 4]) . "\n"];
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
        $administratorPasswordHash = new AdministratorPasswordHash($recognizedHash);

        $this->assertTrue($administratorPasswordHash->isConfigured());
        $this->assertTrue($administratorPasswordHash->isRecognized());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    #[DataProvider('malformedHashProvider')]
    public function testMalformedHashIsConfiguredButRefused(string $malformedHash): void
    {
        $administratorPasswordHash = new AdministratorPasswordHash($malformedHash);

        $this->assertTrue($administratorPasswordHash->isConfigured());
        $this->assertFalse($administratorPasswordHash->isRecognized());

        $this->expectException(InvalidAdministratorPasswordHashException::class);

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }

    #[DataProvider('blankHashProvider')]
    public function testBlankHashIsNotConfiguredAndAccepted(string $blankHash): void
    {
        $administratorPasswordHash = new AdministratorPasswordHash($blankHash);

        $this->assertFalse($administratorPasswordHash->isConfigured());
        $this->assertFalse($administratorPasswordHash->isRecognized());

        $administratorPasswordHash->assertIsAbsentOrRecognized();
    }
}
