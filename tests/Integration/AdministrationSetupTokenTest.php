<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\AdministrationSetupToken;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class AdministrationSetupTokenTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private string $tokenHashFilePath;

    protected function setUp(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->tokenHashFilePath = $dataDirectory . '/' . AdministrationSetupToken::TOKEN_HASH_FILE_NAME;
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testGeneratedTokenIsValidAndOnlyItsHashIsStoredReadableByItsOwnerOnly(): void
    {
        $administrationSetupToken = $this->getAdministrationSetupToken();

        $token = $administrationSetupToken->generate();

        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $token);
        $this->assertSame(hash('sha256', $token), file_get_contents($this->tokenHashFilePath));
        $this->assertSame(0o600, fileperms($this->tokenHashFilePath) & 0o777);
        $this->assertSame(hash('sha256', $token), $administrationSetupToken->currentTokenHash());
        $this->assertTrue($administrationSetupToken->isValid($token));
        $this->assertFalse($administrationSetupToken->isValid($token . 'x'));
        $this->assertFalse($administrationSetupToken->isValid(''));
        $this->assertSame([], glob(dirname($this->tokenHashFilePath) . '/.setup-token*'));
    }

    public function testNewTokenInvalidatesThePreviousOne(): void
    {
        $administrationSetupToken = $this->getAdministrationSetupToken();
        $previousToken = $administrationSetupToken->generate();

        $currentToken = $administrationSetupToken->generate();

        $this->assertNotSame($previousToken, $currentToken);
        $this->assertFalse($administrationSetupToken->isValid($previousToken));
        $this->assertTrue($administrationSetupToken->isValid($currentToken));
    }

    public function testNoTokenFileValidatesNothing(): void
    {
        $administrationSetupToken = $this->getAdministrationSetupToken();

        $this->assertNull($administrationSetupToken->currentTokenHash());
        $this->assertFalse($administrationSetupToken->isValid(''));
    }

    public function testFileThatHoldsNoHashValidatesNothing(): void
    {
        $administrationSetupToken = $this->getAdministrationSetupToken();
        file_put_contents($this->tokenHashFilePath, 'not-a-hash');

        $this->assertNull($administrationSetupToken->currentTokenHash());
        $this->assertFalse($administrationSetupToken->isValid('not-a-hash'));
    }

    public function testDeletedTokenIsNoLongerValid(): void
    {
        $administrationSetupToken = $this->getAdministrationSetupToken();
        $token = $administrationSetupToken->generate();

        $administrationSetupToken->delete();
        $administrationSetupToken->delete();

        $this->assertFileDoesNotExist($this->tokenHashFilePath);
        $this->assertFalse($administrationSetupToken->isValid($token));
    }

    private function getAdministrationSetupToken(): AdministrationSetupToken
    {
        $administrationSetupToken = static::getContainer()->get(AdministrationSetupToken::class);
        $this->assertInstanceOf(AdministrationSetupToken::class, $administrationSetupToken);

        return $administrationSetupToken;
    }
}
