<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Remembers, in the administrator's session, which GEOLOC_OBJECTS the import preview showed and on which stored configuration.
 * The session never holds GEOLOC_OBJECTS itself, only fingerprints: the confirmation reads GEOLOC_OBJECTS again and refuses when either changed.
 */
final readonly class GeolocObjectsImportPreviewSession
{
    private const string SESSION_KEY = 'previewed_geoloc_objects_import';

    public function __construct(private RequestStack $requestStack)
    {
    }

    public function remember(string $contentFingerprint, string $configurationFingerprint): void
    {
        $this->requestStack->getSession()->set(self::SESSION_KEY, [
            'contentFingerprint' => $contentFingerprint,
            'configurationFingerprint' => $configurationFingerprint,
        ]);
    }

    /**
     * @return array{contentFingerprint: string, configurationFingerprint: string}|null null when no preview was shown in this session
     */
    public function findPreviewedFingerprints(): ?array
    {
        $previewedImport = $this->requestStack->getSession()->get(self::SESSION_KEY);
        if (!is_array($previewedImport)) {
            return null;
        }

        $contentFingerprint = $previewedImport['contentFingerprint'] ?? null;
        $configurationFingerprint = $previewedImport['configurationFingerprint'] ?? null;
        if (!is_string($contentFingerprint) || !is_string($configurationFingerprint)) {
            return null;
        }

        return ['contentFingerprint' => $contentFingerprint, 'configurationFingerprint' => $configurationFingerprint];
    }

    public function forget(): void
    {
        $this->requestStack->getSession()->remove(self::SESSION_KEY);
    }
}
