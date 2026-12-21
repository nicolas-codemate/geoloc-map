<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\AdministrationSetupSession;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;

class AdministrationSetupSessionTest extends TestCase
{
    private const string SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED = 'idknownbeforetheaddresswasopened';

    private const string CURRENT_TOKEN_HASH = 'b5bb9d8014a0f9b1d61e21e796d78dccdf1352f23cd32812f4850b878ae4944c';

    public function testStoringTheProofRenewsTheIdOfASessionThatIsNotStartedYet(): void
    {
        $session = new Session(self::createStorageThatRenewsOnlyAStartedSession());
        $session->setId(self::SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED);
        $request = new Request();
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        (new AdministrationSetupSession($requestStack))->storeProof(self::CURRENT_TOKEN_HASH);

        $this->assertNotSame(self::SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED, $session->getId());
        $this->assertSame(self::CURRENT_TOKEN_HASH, $session->get(AdministrationSetupSession::PROOF_ATTRIBUTE_NAME));
    }

    public function testStoringTheProofDestroysTheSessionKnownBeforeTheAddressWasOpened(): void
    {
        $filesystem = new Filesystem();
        $sessionSavePath = $filesystem->tempnam(sys_get_temp_dir(), 'geoloc_map_setup_session_test_');
        $filesystem->remove($sessionSavePath);

        try {
            $sessionKnownBefore = self::createFileSessionWithId($sessionSavePath, self::SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED);
            $sessionKnownBefore->set('visited_page', '/admin/login');
            $sessionKnownBefore->save();

            $session = self::createFileSessionWithId($sessionSavePath, self::SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED);
            $request = new Request();
            $request->setSession($session);
            $requestStack = new RequestStack();
            $requestStack->push($request);

            (new AdministrationSetupSession($requestStack))->storeProof(self::CURRENT_TOKEN_HASH);

            $this->assertNotSame(self::SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED, $session->getId());
            $this->assertSame([], self::createFileSessionWithId($sessionSavePath, self::SESSION_ID_KNOWN_BEFORE_THE_ADDRESS_WAS_OPENED)->all());
        } finally {
            $filesystem->remove($sessionSavePath);
        }
    }

    private static function createFileSessionWithId(string $sessionSavePath, string $sessionId): Session
    {
        $session = new Session(new MockFileSessionStorage($sessionSavePath));
        $session->setId($sessionId);

        return $session;
    }

    /**
     * Behaves like NativeSessionStorage, the storage of the real server: it does not renew the id of a session that is not started.
     */
    private static function createStorageThatRenewsOnlyAStartedSession(): MockArraySessionStorage
    {
        return new class extends MockArraySessionStorage {
            public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
            {
                if (!$this->isStarted()) {
                    return false;
                }

                return parent::regenerate($destroy, $lifetime);
            }
        };
    }
}
