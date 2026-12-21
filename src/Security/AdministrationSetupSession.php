<?php

declare(strict_types=1);

namespace App\Security;

use App\Model\PendingAdministrationSetup;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What the setup page keeps in the session: the proof that this browser opened the setup address, which is the hash of
 * its token (a restart prints a new token, so an older proof opens nothing), and the setup form waiting to be saved.
 */
final readonly class AdministrationSetupSession
{
    public const string PROOF_ATTRIBUTE_NAME = 'administration_setup_proof';

    public const string PENDING_SETUP_ATTRIBUTE_NAME = 'administration_setup_pending';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Starts a new session id, so a session id known before the setup address was opened does not get the proof.
     */
    public function storeProof(string $currentTokenHash): void
    {
        $session = $this->requestStack->getSession();
        $session->migrate(true);
        $session->set(self::PROOF_ATTRIBUTE_NAME, $currentTokenHash);
    }

    public function holdsProof(): bool
    {
        return is_string($this->requestStack->getSession()->get(self::PROOF_ATTRIBUTE_NAME));
    }

    public function holdsProofOf(string $currentTokenHash): bool
    {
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
}
