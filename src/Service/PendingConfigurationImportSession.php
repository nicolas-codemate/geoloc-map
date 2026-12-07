<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Remembers, in the administrator's session, which uploaded file waits for confirmation and the stored configuration it was previewed on.
 * The session never holds the file itself: it stays encrypted in PendingConfigurationImportStore.
 */
final readonly class PendingConfigurationImportSession
{
    private const string SESSION_KEY = 'pending_configuration_import';

    public function __construct(
        private RequestStack $requestStack,
        private PendingConfigurationImportStore $pendingConfigurationImportStore,
    ) {
    }

    /**
     * Replaces the file waiting for confirmation, if any.
     */
    public function start(string $fileContents, string $configurationFingerprint): void
    {
        $this->discard();

        $pendingImportId = $this->pendingConfigurationImportStore->save($fileContents);
        $this->requestStack->getSession()->set(self::SESSION_KEY, [
            'id' => $pendingImportId,
            'fingerprint' => $configurationFingerprint,
        ]);
    }

    /**
     * Returns null, after discarding the pending import, when no file waits or its file expired or cannot be decrypted.
     */
    public function findReadable(): ?PendingConfigurationImport
    {
        $pendingImportReference = $this->findReference();
        if (null === $pendingImportReference) {
            $this->discard();

            return null;
        }

        $fileContents = $this->pendingConfigurationImportStore->read($pendingImportReference['id']);
        if (null === $fileContents) {
            $this->discard();

            return null;
        }

        return new PendingConfigurationImport($pendingImportReference['id'], $pendingImportReference['fingerprint'], $fileContents);
    }

    /**
     * Deletes the file waiting for confirmation and forgets it.
     */
    public function discard(): void
    {
        $pendingImportReference = $this->findReference();
        if (null !== $pendingImportReference) {
            $this->pendingConfigurationImportStore->delete($pendingImportReference['id']);
        }

        $this->requestStack->getSession()->remove(self::SESSION_KEY);
    }

    /**
     * @return array{id: string, fingerprint: string}|null
     */
    private function findReference(): ?array
    {
        $pendingImport = $this->requestStack->getSession()->get(self::SESSION_KEY);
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
