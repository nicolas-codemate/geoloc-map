<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\DatabaseConfigurationState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DatabaseConfigurationStateTest extends TestCase
{
    /**
     * @return iterable<string, array{DatabaseConfigurationState, bool}>
     */
    public static function encryptionKeyPresenceProvider(): iterable
    {
        yield 'configured' => [DatabaseConfigurationState::Configured, true];
        yield 'password hash missing' => [DatabaseConfigurationState::PasswordHashMissing, true];
        yield 'encryption key missing' => [DatabaseConfigurationState::EncryptionKeyMissing, false];
        yield 'both missing' => [DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing, false];
    }

    #[DataProvider('encryptionKeyPresenceProvider')]
    public function testStateTellsWhetherAnEncryptionKeyIsPresent(DatabaseConfigurationState $databaseConfigurationState, bool $expectedEncryptionKeyPresence): void
    {
        $this->assertSame($expectedEncryptionKeyPresence, $databaseConfigurationState->hasEncryptionKey());
    }
}
