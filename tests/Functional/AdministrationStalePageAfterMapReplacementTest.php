<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\ConfigurationReplacementTrait;
use App\Tests\Support\ErrorSummaryAssertionsTrait;
use App\Tests\Support\GeolocatedObjectsPoolCleanupTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Tests\Support\TimeRulesPageTrait;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AdministrationStalePageAfterMapReplacementTest extends WebTestCase
{
    use ConfigurationReplacementTrait;
    use ErrorSummaryAssertionsTrait;
    use GeolocatedObjectsPoolCleanupTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;
    use TimeRulesPageTrait;

    private const array MAP_BEFORE_THE_REPLACEMENT = [
        'mapName' => 'fleet',
        'default_zoom_level' => 12,
        'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']],
    ];

    private const array MAP_AFTER_THE_REPLACEMENT = [
        'mapName' => 'fleet',
        'default_zoom_level' => 7,
        'time_ranges' => [['days' => ['Sunday'], 'startTime' => 'open']],
    ];

    /**
     * @return iterable<string, array{Closure(self, KernelBrowser): void}>
     */
    public static function mapReplacementProvider(): iterable
    {
        yield 'file import' => [static fn (self $test, KernelBrowser $client) => $test->importThroughTheAdministration($client, [self::MAP_AFTER_THE_REPLACEMENT])];
        yield 'console import' => [static fn (self $test, KernelBrowser $client) => $test->importThroughTheConsole($client, [self::MAP_AFTER_THE_REPLACEMENT])];
        yield 'backup restore' => [static fn (self $test, KernelBrowser $client) => $test->restoreABackupThroughTheAdministration($client, [self::MAP_AFTER_THE_REPLACEMENT])];
        yield 'deletion, then a new map of the same name' => [static function (self $test, KernelBrowser $client): void {
            $client->request('GET', '/admin/maps/fleet/delete');
            $client->submitForm('Supprimer la carte');
            self::assertResponseRedirects('/admin');
            $test->storeMapConfigurations([self::MAP_AFTER_THE_REPLACEMENT]);
        }];
    }

    /**
     * @param Closure(self, KernelBrowser): void $replaceTheMap
     */
    #[DataProvider('mapReplacementProvider')]
    public function testSavingTheTimeRulesFromAPageOpenedBeforeAReplacementOfTheMapIsRefused(Closure $replaceTheMap): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_BEFORE_THE_REPLACEMENT]);
        $stalePageCrawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $replaceTheMap($this, $client);

        $this->submitTimeRules($client, $stalePageCrawler, [['weekdays' => ['Saturday'], 'mode' => 'closed_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $refusedCrawler = $client->getCrawler();
        $this->assertStringContainsString('La carte a été modifiée entre-temps.', $refusedCrawler->filter('form > ul')->text());
        $this->assertSame([['days' => ['Sunday'], 'startTime' => 'open']], $this->fetchStoredTimeRules('fleet'));

        $this->submitTimeRules($client, $refusedCrawler, [['weekdays' => ['Saturday'], 'mode' => 'closed_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([['days' => ['Sunday'], 'startTime' => 'open']], $this->fetchStoredTimeRules('fleet'));
    }

    /**
     * @param Closure(self, KernelBrowser): void $replaceTheMap
     */
    #[DataProvider('mapReplacementProvider')]
    public function testSavingTheSettingsFromAPageOpenedBeforeAReplacementOfTheMapIsRefused(Closure $replaceTheMap): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_BEFORE_THE_REPLACEMENT]);
        $staleForm = $client->request('GET', '/admin/maps/fleet/edit')->selectButton('Enregistrer')->form(['map_settings[defaultZoomLevel]' => '15']);
        $replaceTheMap($this, $client);

        $refusedCrawler = $client->submit($staleForm);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('La carte a été modifiée entre-temps. Rechargez la page pour voir ses réglages actuels', $refusedCrawler->filter('form > ul')->text());
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($refusedCrawler, 'Non enregistré', 1);
        $this->assertSame('15', $refusedCrawler->filter('#map_settings_defaultZoomLevel')->attr('value'));
        $this->assertSame(7, $this->fetchStoredZoomLevel());

        $client->submit($refusedCrawler->selectButton('Enregistrer')->form());

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(7, $this->fetchStoredZoomLevel());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusableDisplayedMapIdProvider(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'empty' => [''];
        yield 'missing' => [null];
        yield 'id of a map stored later' => ['999999'];
    }

    #[DataProvider('unusableDisplayedMapIdProvider')]
    public function testASubmissionThatDoesNotTellWhichMapThePageShowedIsRefused(?string $displayedMapId): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_BEFORE_THE_REPLACEMENT]);

        foreach (['map_settings' => ['/admin/maps/fleet/edit', 'Enregistrer'], 'time_rules' => [$this->timeRulesUrl('fleet'), self::SAVE_TIME_RULES_BUTTON_LABEL]] as $formName => [$address, $buttonLabel]) {
            $phpValues = $client->request('GET', $address)->selectButton($buttonLabel)->form()->getPhpValues();
            unset($phpValues[$formName]['displayedMapId']);
            if (null !== $displayedMapId) {
                $phpValues[$formName]['displayedMapId'] = $displayedMapId;
            }

            $refusedCrawler = $client->request('POST', $address, $phpValues);

            self::assertResponseStatusCodeSame(422);
            $this->assertStringContainsString('La carte a été modifiée entre-temps.', $refusedCrawler->filter('form > ul')->text(), $formName);
        }
    }

    private function fetchStoredZoomLevel(): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT default_zoom_level FROM map_definition WHERE name = ?', ['fleet']);
    }
}
