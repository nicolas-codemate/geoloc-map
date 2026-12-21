<?php

declare(strict_types=1);

namespace App\Security;

use App\Model\AdministrationSetupAddress;
use App\Model\PendingAdministrationSetup;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What the setup page keeps in the session: the proof that this browser opened the setup address, which is the hash of
 * its token (a restart prints a new token, so an older proof opens nothing), and the setup form waiting to be saved.
 * The proof cookie lets the gate leave the session of any other visitor unstarted, so its 404 sets no cookie and writes no session file.
 */
final readonly class AdministrationSetupSession
{
    public const string PROOF_ATTRIBUTE_NAME = 'administration_setup_proof';

    public const string PENDING_SETUP_ATTRIBUTE_NAME = 'administration_setup_pending';

    public const string PROOF_COOKIE_NAME = 'admin_setup_proof';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Starts a new session id, so a session id known before the setup address was opened does not get the proof.
     * Returns the proof cookie to send with the response: the session id signed with the token hash.
     */
    public function storeProof(string $currentTokenHash): Cookie
    {
        $session = $this->requestStack->getSession();
        // The native storage only renews the id of a started session.
        $session->start();
        $session->migrate(true);
        $session->set(self::PROOF_ATTRIBUTE_NAME, $currentTokenHash);

        return Cookie::create(self::PROOF_COOKIE_NAME, self::signSessionId($session->getId(), $currentTokenHash))
            ->withPath(AdministrationSetupAddress::PATH)
            ->withSecure(true)
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    /**
     * Once the setup is saved, the token hash that signed the proof cookie is gone: the cookie is only required to be present.
     */
    public function holdsProof(Request $request): bool
    {
        if (!$request->hasPreviousSession() || !$request->cookies->has(self::PROOF_COOKIE_NAME)) {
            return false;
        }

        return is_string($this->requestStack->getSession()->get(self::PROOF_ATTRIBUTE_NAME));
    }

    public function holdsProofOf(Request $request, string $currentTokenHash): bool
    {
        if (!self::carriesProofCookieOfItsSession($request, $currentTokenHash)) {
            return false;
        }

        $storedProof = $this->requestStack->getSession()->get(self::PROOF_ATTRIBUTE_NAME);
        if (!is_string($storedProof)) {
            return false;
        }

        return hash_equals($currentTokenHash, $storedProof);
    }

    public function storePendingSetup(PendingAdministrationSetup $pendingAdministrationSetup): void
    {
        $this->requestStack->getSession()->set(self::PENDING_SETUP_ATTRIBUTE_NAME, $pendingAdministrationSetup);
    }

    public function findPendingSetup(): ?PendingAdministrationSetup
    {
        $pendingAdministrationSetup = $this->requestStack->getSession()->get(self::PENDING_SETUP_ATTRIBUTE_NAME);
        if (!$pendingAdministrationSetup instanceof PendingAdministrationSetup) {
            return null;
        }

        return $pendingAdministrationSetup;
    }

    public function clear(): void
    {
        $session = $this->requestStack->getSession();
        $session->remove(self::PROOF_ATTRIBUTE_NAME);
        $session->remove(self::PENDING_SETUP_ATTRIBUTE_NAME);
    }

    private static function carriesProofCookieOfItsSession(Request $request, string $currentTokenHash): bool
    {
        if (!$request->hasPreviousSession()) {
            return false;
        }

        $sessionId = $request->cookies->get($request->getSession()->getName());
        $proofCookieValue = $request->cookies->get(self::PROOF_COOKIE_NAME);
        if (!is_string($sessionId) || !is_string($proofCookieValue)) {
            return false;
        }

        return hash_equals(self::signSessionId($sessionId, $currentTokenHash), $proofCookieValue);
    }

    private static function signSessionId(string $sessionId, string $currentTokenHash): string
    {
        return hash_hmac('sha256', $sessionId, $currentTokenHash);
    }
}
