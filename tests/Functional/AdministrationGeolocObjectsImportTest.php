<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Controller\Admin\AdministrationGeolocObjectsImportConfirmController;
use App\Controller\Admin\AdministrationGeolocObjectsImportPreviewController;
use App\Form\ExpiredFormMessage;
use App\Repository\MapDefinitionRepository;
use App\Tests\Support\AdministrationPageAssertionsTrait;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\ErrorHandler\BufferingLogger;

class AdministrationGeolocObjectsImportTest extends WebTestCase
{
    use AdministrationPageAssertionsTrait;
    use AdministrationSecurityHeadersAssertionsTrait;
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string PREVIEW_PATH = '/admin/configuration/geoloc-objects';

    private const string DEVIATION_FIXTURE_PATH = './tests/Fixtures/geoloc_objects_with_deviations.json';

    private const array TEST_FIXTURE_MAP_NAMES = [
        'test_map_always_open',
        'test_map_weekdays',
        'test_map_holidays',
        'test_map_custom_message',
        'test_map_always_closed',
        'test_map_no_objects',
    ];

    private const string IMPORT_BUTTON_LABEL = 'Importer les cartes';

    private const string BACKUP_FAILED_WARNING = "Les modifications sont enregistrées, mais la sauvegarde automatique a échoué\u{202F}: l'erreur est journalisée.";

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEmptyBaseProposesTheImportOfGeolocObjects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h2', "Aucune carte pour l'instant.");
        self::assertSelectorTextContains('[data-geoloc-objects-import-proposal]', "GEOLOC_OBJECTS contient 6 cartes\u{202F}: importez-les pour retrouver les cartes que le mode json servait.");
        $this->assertSame(self::PREVIEW_PATH, $crawler->selectLink("Voir l'aperçu de l'import")->attr('href'));
        $this->assertSame('/admin/configuration', $crawler->selectLink('Importer un autre fichier')->attr('href'));
        $this->assertSame('/admin/maps/new', $crawler->selectLink('Créer la première carte')->attr('href'));
    }

    public function testPreviewListsTheMapsOfGeolocObjectsAsAdded(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', "Aperçu de l'import de GEOLOC_OBJECTS");
        $this->assertBreadcrumbLeadsBackTo($previewCrawler, 'Cartes', '/admin', "Aperçu de l'import de GEOLOC_OBJECTS");
        $this->assertSame('/admin', $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($previewCrawler)->attr('href'));
        $this->assertSame(self::TEST_FIXTURE_MAP_NAMES, $this->readPreviewMapNames($previewCrawler, 'added'));
        $this->assertSame([], $this->readPreviewMapNames($previewCrawler, 'deleted'));
        self::assertSelectorNotExists('[data-import-warnings]');
        self::assertSelectorTextContains('[data-geoloc-objects-retry]', 'Un fichier monté est relu à chaque page.');
        self::assertResponseHasAdministrationSecurityHeaders($client);
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testPreviewShowsEachDeviationWithItsPosition(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH));

        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);

        self::assertResponseIsSuccessful();
        $this->assertSame(['delivery_fleet', 'my car', 'Admin'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $warnings = $this->readWarnings($previewCrawler);
        $this->assertCount(15, $warnings);
        $this->assertContains("Carte «\u{202F}delivery_fleet\u{202F}» (1re du fichier), time_ranges[0].days[0]\u{202F}: «\u{202F}Mondy\u{202F}» n'est pas un jour reconnu. Le jour est ignoré.", $warnings);
        $this->assertContains("2e carte du fichier\u{202F}: la carte doit être un objet JSON. La carte est ignorée\u{202F}: le mode json ne la sert à aucune adresse.", $warnings);
        $this->assertStringContainsString(
            "Chaque valeur est importée telle que le mode json la servait\u{202F}: gardée, remplacée ou ignorée, comme l'indique son avertissement.",
            $previewCrawler->filterXPath('//section[h2="Avertissements"]/p')->text(),
        );
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testConfirmationImportsTheMapsThenFlashesAndLogsEachDeviation(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-21 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [],
            fn () => $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH),
            keepKernelBetweenRequests: true,
        );
        $logger = new BufferingLogger();
        static::getContainer()->set('monolog.logger.configuration_backup', $logger);
        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);
        $previewedWarnings = $this->readWarnings($previewCrawler);

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin');
        $this->assertSame(['delivery_fleet', 'my car', 'Admin'], $this->fetchStoredMapNamesOrderedBy('id'));
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertStringContainsString('-initial-3maps', $backupFileNames[0]);
        $this->assertSame(
            array_map(static fn (string $warning): string => 'GEOLOC_OBJECTS imported with a warning: ' . $warning, $previewedWarnings),
            $this->readWarningLogMessages($logger),
        );

        $listCrawler = $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="success"]', "GEOLOC_OBJECTS a été importé\u{202F}: 3 cartes.");
        $this->assertSame(
            array_map(static fn (string $warning): string => "Avertissement\u{202F}: " . $warning, $previewedWarnings),
            $listCrawler->filter('[data-flash-type="warning"]')->each(static fn (Crawler $flashMessage): string => $flashMessage->text()),
        );
        $this->assertCount(3, $listCrawler->filter('tbody tr'));
        self::assertSelectorNotExists('[data-geoloc-objects-import-proposal]');
    }

    public function testBaseWithMapsShowsNoProposalAndItsPreviewRedirects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-geoloc-objects-import-proposal]');

        $client->request('GET', self::PREVIEW_PATH);

        self::assertResponseRedirects('/admin', 303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', AdministrationGeolocObjectsImportPreviewController::BASE_HOLDS_MAPS_MESSAGE);
        $this->assertSame(['fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testUnreadableGeolocObjectsShowsItsLikelyCausesWithoutTheReason(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue('[{"mapName": '));

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-geoloc-objects-unreadable]', "GEOLOC_OBJECTS ne peut pas être lu\u{202F}: ses cartes ne peuvent pas être proposées à l'import.");
        self::assertSelectorTextContains('main', "Causes probables\u{202F}: le fichier indiqué est absent ou illisible, ou Docker Compose a coupé ou vidé la valeur");
        $this->assertStringNotContainsString('Syntax error', (string) $client->getResponse()->getContent());
        self::assertSelectorNotExists('[data-geoloc-objects-import-proposal]');
        $this->assertSame('/admin/configuration', $crawler->selectLink('Importer un autre fichier')->attr('href'));
        $this->assertSame('/admin/maps/new', $crawler->selectLink('Créer la première carte')->attr('href'));

        $client->request('GET', self::PREVIEW_PATH);
        self::assertResponseRedirects('/admin', 303);
    }

    public function testGeolocObjectsWithoutImportableMapShowsItsErrorsAndNoImportButton(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue('["x", {"mapName": "admin"}]'));

        $listCrawler = $client->request('GET', '/admin');

        self::assertSelectorTextContains('[data-geoloc-objects-no-importable-map]', "GEOLOC_OBJECTS ne contient aucune carte importable\u{202F}: le mode json n'en servait aucune.");
        $this->assertSame(self::PREVIEW_PATH, $listCrawler->selectLink('Voir le détail')->attr('href'));

        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-import-errors] li', "fichier\u{202F}: Aucune carte du fichier ne peut être importée\u{202F}: chacune est ignorée, pour la raison donnée par son avertissement.");
        $this->assertCount(2, $this->readWarnings($previewCrawler));
        $this->assertCount(0, $previewCrawler->selectButton(self::IMPORT_BUTTON_LABEL));
        $this->assertSame('Retour', $this->findFirstControlOfTheEndAlignedButtonRow($previewCrawler)->text());
    }

    public function testEmptyGeolocObjectsPreviewRedirectsToTheMapList(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue(''));

        $client->request('GET', self::PREVIEW_PATH);

        self::assertResponseRedirects('/admin', 303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="info"]', "GEOLOC_OBJECTS ne contient aucune carte\u{202F}: rien à importer.");
    }

    public function testConfirmationWithoutAValidTokenImportsNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);

        $client->submit($this->findImportForm($previewCrawler), ['_token' => 'forged']);

        self::assertResponseRedirects(self::PREVIEW_PATH, 303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', ExpiredFormMessage::TEXT);
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->findBackupFileNames());
    }

    public function testConfirmationWithoutAPreviewInTheSessionImportsNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $importForm = $this->findImportForm($client->request('GET', self::PREVIEW_PATH));
        $this->replaceGeolocObjectsEnvironmentValue('["x"]');
        $client->request('GET', self::PREVIEW_PATH);
        self::assertResponseIsSuccessful();
        $this->replaceGeolocObjectsEnvironmentValue('./tests/Fixtures/geoloc_test.json');

        $client->submit($importForm);

        self::assertResponseRedirects(self::PREVIEW_PATH, 303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', AdministrationGeolocObjectsImportConfirmController::NO_PREVIEWED_IMPORT_MESSAGE);
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testGeolocObjectsChangedSinceThePreviewIsNotImported(): void
    {
        $geolocObjectsFilePath = '';
        $client = $this->createLoggedInAdministrationClientWithMaps([], function () use (&$geolocObjectsFilePath): void {
            $geolocObjectsFilePath = $this->getTemporarySqliteDirectory() . '/geoloc.json';
            file_put_contents($geolocObjectsFilePath, '[{"mapName": "first_version"}]');
            $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsFilePath);
        });
        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);
        file_put_contents($geolocObjectsFilePath, '[{"mapName": "corrected_version"}]');

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects(self::PREVIEW_PATH, 303);
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
        $previewCrawler = $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', AdministrationGeolocObjectsImportConfirmController::GEOLOC_OBJECTS_CHANGED_MESSAGE);
        $this->assertSame(['corrected_version'], $this->readPreviewMapNames($previewCrawler, 'added'));

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects('/admin', 303);
        $this->assertSame(['corrected_version'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testMapStoredSinceThePreviewLeavesTheBaseUntouched(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);
        $this->storeMapConfigurations([['mapName' => 'map_created_meanwhile']]);

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects('/admin', 303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', AdministrationGeolocObjectsImportConfirmController::CONFIGURATION_CHANGED_MESSAGE);
        $this->assertSame(['map_created_meanwhile'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->findBackupFileNames());

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects(self::PREVIEW_PATH, 303);
        $client->followRedirect();
        self::assertResponseRedirects('/admin', 303);
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            [AdministrationGeolocObjectsImportConfirmController::NO_PREVIEWED_IMPORT_MESSAGE, AdministrationGeolocObjectsImportPreviewController::BASE_HOLDS_MAPS_MESSAGE],
            $listCrawler->filter('[data-flash-type="error"]')->each(static fn (Crawler $flashMessage): string => $flashMessage->text()),
        );
    }

    public function testMapStoredWhileThePreviewIsBuiltRedirectsToTheMapList(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], keepKernelBetweenRequests: true);
        $managerRegistry = static::getContainer()->get('doctrine');
        $this->assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        static::getContainer()->set(MapDefinitionRepository::class, $this->createRepositoryStoringAMapOnceTheBaseIsFoundEmpty(
            $managerRegistry,
            fn () => $this->storeMapConfigurations([['mapName' => 'map_created_meanwhile']]),
        ));

        $client->request('GET', self::PREVIEW_PATH);

        self::assertResponseRedirects('/admin', 303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', AdministrationGeolocObjectsImportPreviewController::BASE_HOLDS_MAPS_MESSAGE);
        $this->assertSame(['map_created_meanwhile'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testFailureWhileStoringKeepsTheBaseEmptyLogsNoDeviationAndLeadsBackToThePreview(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [],
            fn () => $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH),
            keepKernelBetweenRequests: true,
        );
        $logger = new BufferingLogger();
        static::getContainer()->set('monolog.logger.configuration_backup', $logger);
        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);
        $this->assertNotSame([], $this->readWarnings($previewCrawler));
        $this->makeEveryFlushFailWithALostConnection();

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects(self::PREVIEW_PATH, 303);
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->findBackupFileNames());
        $this->assertSame([], $this->readWarningLogMessages($logger));
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', "L'import a échoué\u{202F}: aucune modification n'a été enregistrée.");
        self::assertSelectorExists('button:contains("' . self::IMPORT_BUTTON_LABEL . '")');
    }

    public function testInlineGeolocObjectsIsImportedLikeAFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue(
            '[{"mapName": "inline_map", "refresh_interval": 1500, "objects": [{"name": "Car", "enable_sandbox": true}]}]',
        ));

        $listCrawler = $client->request('GET', '/admin');
        self::assertSelectorTextContains('[data-geoloc-objects-import-proposal]', "GEOLOC_OBJECTS contient 1 carte\u{202F}:");
        $previewCrawler = $client->click($listCrawler->selectLink("Voir l'aperçu de l'import")->link());
        $this->assertSame(['inline_map'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $this->assertCount(1, $this->readWarnings($previewCrawler));

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects('/admin', 303);
        $this->assertSame(['inline_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(1500, (int) $this->getDatabaseConnection()->fetchOne('SELECT refresh_interval FROM map_definition'));
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="success"]', "GEOLOC_OBJECTS a été importé\u{202F}: 1 carte.");
    }

    public function testBackupThatCannotBeWrittenAfterTheImportShowsAWarningAndKeepsTheMaps(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $previewCrawler = $client->request('GET', self::PREVIEW_PATH);
        touch($this->getTemporarySqliteDirectory() . '/backups');

        $client->submit($this->findImportForm($previewCrawler));

        self::assertResponseRedirects('/admin', 303);
        $this->assertSame(self::TEST_FIXTURE_MAP_NAMES, $this->fetchStoredMapNamesOrderedBy('id'));
        $listCrawler = $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="success"]', "GEOLOC_OBJECTS a été importé\u{202F}: 6 cartes.");
        $this->assertSame(
            ["Aucune sauvegarde de l'état précédent\u{202F}: elle n'a pas pu être écrite.", self::BACKUP_FAILED_WARNING],
            $listCrawler->filter('[data-flash-type="warning"]')->each(static fn (Crawler $flashMessage): string => $flashMessage->text()),
        );
    }

    public function testConfirmationReplayedAfterTheImportedMapsWereDeletedImportsNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue('[{"mapName": "inline_map"}]'));
        $importForm = $this->findImportForm($client->request('GET', self::PREVIEW_PATH));
        $client->submit($importForm);
        self::assertResponseRedirects('/admin', 303);
        $deletionCrawler = $client->request('GET', '/admin/maps/inline_map/delete');
        $client->submit($deletionCrawler->selectButton('Supprimer la carte')->form());
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));

        $client->submit($importForm);

        self::assertResponseRedirects(self::PREVIEW_PATH, 303);
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
        $client->followRedirect();
        self::assertSelectorTextSame('[data-flash-type="error"]', AdministrationGeolocObjectsImportConfirmController::NO_PREVIEWED_IMPORT_MESSAGE);
    }

    /**
     * @param Closure(): void $storeMapMeanwhile
     */
    private function createRepositoryStoringAMapOnceTheBaseIsFoundEmpty(ManagerRegistry $managerRegistry, Closure $storeMapMeanwhile): MapDefinitionRepository
    {
        return new class ($managerRegistry, $storeMapMeanwhile) extends MapDefinitionRepository {
            private bool $baseFoundEmpty = false;

            private bool $mapStored = false;

            /**
             * @param Closure(): void $storeMapMeanwhile
             */
            public function __construct(ManagerRegistry $managerRegistry, private readonly Closure $storeMapMeanwhile)
            {
                parent::__construct($managerRegistry);
            }

            public function hasAnyMapDefinition(): bool
            {
                $hasAnyMapDefinition = parent::hasAnyMapDefinition();
                $this->baseFoundEmpty = !$hasAnyMapDefinition;

                return $hasAnyMapDefinition;
            }

            public function computeConfigurationFingerprint(): string
            {
                if ($this->baseFoundEmpty && !$this->mapStored) {
                    $this->mapStored = true;
                    ($this->storeMapMeanwhile)();
                }

                return parent::computeConfigurationFingerprint();
            }
        };
    }

    /**
     * @return list<string>
     */
    private function readWarningLogMessages(BufferingLogger $logger): array
    {
        $warningLogMessages = [];
        foreach ($logger->cleanLogs() as [$loggedLevel, $loggedMessage]) {
            if (LogLevel::WARNING === $loggedLevel) {
                $warningLogMessages[] = $loggedMessage;
            }
        }

        return $warningLogMessages;
    }

    private function findImportForm(Crawler $previewCrawler): Form
    {
        return $previewCrawler->selectButton(self::IMPORT_BUTTON_LABEL)->form();
    }

    /**
     * @return list<string>
     */
    private function readWarnings(Crawler $previewCrawler): array
    {
        return $previewCrawler->filter('[data-import-warnings] li')->each(static fn (Crawler $warningItem): string => $warningItem->text());
    }

    /**
     * @return list<string>
     */
    private function readPreviewMapNames(Crawler $previewCrawler, string $previewCategory): array
    {
        return $previewCrawler
            ->filter(sprintf('[data-preview-maps="%s"] [data-preview-map-name]', $previewCategory))
            ->each(static fn (Crawler $mapNameItem): string => $mapNameItem->text());
    }
}
