<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\DatabaseMapConfigurationSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * For WebTestCase classes that also use TemporarySqliteDatabaseTrait.
 */
trait TimeRulesPageTrait
{
    private const string SAVE_TIME_RULES_BUTTON_LABEL = 'Enregistrer les règles horaires';

    private function timeRulesUrl(string $mapName): string
    {
        return '/admin/maps/' . $mapName . '/time-rules';
    }

    /**
     * @param array<int|string, array<string, mixed>> $timeRules
     */
    private function submitTimeRules(KernelBrowser $client, Crawler $crawler, array $timeRules): void
    {
        $form = $crawler->selectButton(self::SAVE_TIME_RULES_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = $timeRules;

        $client->request('POST', $form->getUri(), $phpValues);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchStoredTimeRules(string $mapName): array
    {
        $mapConfiguration = $this->getService(DatabaseMapConfigurationSource::class)->findByMapName($mapName);
        $this->assertIsArray($mapConfiguration);

        return $mapConfiguration['time_ranges'] ?? [];
    }
}
