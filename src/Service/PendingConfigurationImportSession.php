<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PendingConfigurationPurpose;
use App\Model\PendingConfigurationImport;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Remembers, in the administrator's session, which uploaded file waits for confirmation and the stored configuration it was previewed on.
 * An import and a restore from a file each have their own pending file.
 * The session never holds the file itself: it stays encrypted in PendingConfigurationImportStore.
 */
final readonly class PendingConfigurationImportSession
{
    public function __construct(
        private RequestStack $requestStack,
        private PendingConfigurationImportStore $pendingConfigurationImportStore,
    ) {
    }

    /**
     * Replaces the file waiting for confirmation for this purpose, if any.
     */
    public function start(PendingConfigurationPurpose $purpose, string $fileContents, string $configurationFingerprint): void
    {
        $this->discard($purpose);

        $pendingImportId = $this->pendingConfigurationImportStore->save($fileContents);
        $this->requestStack->getSession()->set($purpose->getSessionKey(), [
            'id' => $pendingImportId,
            'fingerprint' => $configurationFingerprint,
        ]);
    }

    /**
     * Returns null, after discarding the pending file, when no file waits or its file expired or cannot be decrypted.
     */
    public function findReadable(PendingConfigurationPurpose $purpose): ?PendingConfigurationImport
    {
        $pendingImportReference = $this->findReference($purpose);
        if (null === $pendingImportReference) {
            $this->discard($purpose);

            return null;
        }

        $fileContents = $this->pendingConfigurationImportStore->read($pendingImportReference['id']);
        if (null === $fileContents) {
            $this->discard($purpose);

            return null;
        }

        return new PendingConfigurationImport($pendingImportReference['id'], $pendingImportReference['fingerprint'], $fileContents);
    }

    /**
     * Deletes the file waiting for confirmation for this purpose and forgets it.
     */
    public function discard(PendingConfigurationPurpose $purpose): void
    {
        $pendingImportReference = $this->findReference($purpose);
        if (null !== $pendingImportReference) {
            $this->pendingConfigurationImportStore->delete($pendingImportReference['id']);
        }

        $this->requestStack->getSession()->remove($purpose->getSessionKey());
    }

    /**
     * @return array{id: string, fingerprint: string}|null
     */
    private function findReference(PendingConfigurationPurpose $purpose): ?array
    {
        $pendingImport = $this->requestStack->getSession()->get($purpose->getSessionKey());
        if (!is_array($pendingImport)) {
            return null;
        }

        $pendingImportId = $pendingImport['id'] ?? null;
        $configurationFingerprint = $pendingImport['fingerprint'] ?? null;
        if (!is_string($pendingImportId) || !is_string($configurationFingerprint)) {
            return null;
        }

        return ['id' => $pendingImportId, 'fingerprint' => $configurationFingerprint];
    }
}
