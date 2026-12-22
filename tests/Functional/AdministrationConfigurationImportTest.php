<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Form\ConfigurationImportType;
use App\Form\ExpiredFormMessage;
use App\Service\ConfigurationBackupRecorder;
use App\Service\MapConfigurationExporter;
use App\Service\PendingConfigurationImportStore;
use App\Tests\Support\AdministrationPageAssertionsTrait;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\ErrorSummaryAssertionsTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class AdministrationConfigurationImportTest extends WebTestCase
{
    use AdministrationPageAssertionsTrait;
    use AdministrationSecurityHeadersAssertionsTrait;
    use ClockSensitiveTrait;
    use ErrorSummaryAssertionsTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-4c9b2f';

    private const string NO_PENDING_IMPORT_MESSAGE = 'Aucun import en attente : déposez à nouveau le fichier.';

    private const string NEW_SECRET_API_KEY = 'new-secret-api-key-7e1d08';

    private const string PREVIEW_PATH = '/admin/configuration/import/preview';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testPageShowsTheImportForm(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Importer une configuration');
        $importForm = $crawler->selectButton("Voir l'aperçu")->form();
        $this->assertSame('POST', $importForm->getMethod());
        $this->assertStringEndsWith('/admin/configuration/import', $importForm->getUri());
        $this->assertSame('multipart/form-data', $crawler->filter('form[name="configuration_import"]')->attr('enctype'));
        $this->assertCount(1, $crawler->filter('input[type="file"][name="configuration_import[configurationFile]"]'));
    }

    public function testValidFileShowsThePreviewAndLeavesTheStoredConfigurationUnchanged(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            $this->buildMap('kept_map'),
            $this->buildMap('changed_map'),
            $this->buildMap('removed_map'),
        ]);
        $fingerprintBeforeUpload = $this->computeStoredConfigurationFingerprint();

        $this->uploadConfigurationFile($client, $this->encodeMaps([
            $this->buildMap('kept_map'),
            $this->buildMap('changed_map', 45.0),
            $this->buildMapWithSecretObject('new_map'),
        ]));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', "Aperçu de l'import");
        $this->assertBreadcrumbLeadsBackTo($previewCrawler, 'Export et import', '/admin/configuration', 'Aperçu');
        $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($previewCrawler);
        self::assertSelectorTextSame(
            'p[role="note"]',
            "La configuration importée remplacera toute la configuration actuelle. La configuration actuelle est d'abord sauvegardée, sauf si des objets ne peuvent pas être déchiffrés : pour annuler l'import, restaurez cette sauvegarde depuis Sauvegardes.",
        );
        $this->assertSame('/admin/backups', $previewCrawler->filter('p[role="note"] a')->attr('href'));
        $this->assertStringContainsString('Le fichier contient 3 cartes.', $previewCrawler->filter('main')->text());
        $this->assertSame(['new_map'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $this->assertSame(['changed_map'], $this->readPreviewMapNames($previewCrawler, 'modified'));
        $this->assertSame(['removed_map'], $this->readPreviewMapNames($previewCrawler, 'deleted'));
        self::assertSelectorTextSame('[data-unchanged-map-count]', '1 carte inchangée.');
        self::assertResponseHasAdministrationSecurityHeaders($client);

        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
        $this->assertSame($fingerprintBeforeUpload, $this->computeStoredConfigurationFingerprint());

        $pendingImportFilePaths = $this->findPendingImportFilePaths();
        $this->assertCount(1, $pendingImportFilePaths);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) file_get_contents($pendingImportFilePaths[0]));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $this->readSessionFileContents($client));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function deletedMapConsequenceProvider(): iterable
    {
        yield 'one deleted map' => [
            ['removed_map'],
            'Ses objets et ses règles horaires seront supprimés, et son adresse publique ne fonctionnera plus, y compris sur les sites où cette carte est intégrée.',
        ];
        yield 'two deleted maps' => [
            ['first_removed_map', 'second_removed_map'],
            'Leurs objets et leurs règles horaires seront supprimés, et leurs adresses publiques ne fonctionneront plus, y compris sur les sites où ces cartes sont intégrées.',
        ];
    }

    /**
     * @param list<string> $deletedMapNames
     */
    #[DataProvider('deletedMapConsequenceProvider')]
    public function testPreviewAgreesTheConsequenceOfTheDeletionWithTheNumberOfDeletedMaps(array $deletedMapNames, string $expectedConsequence): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            $this->buildMap('kept_map'),
            ...array_map(fn (string $deletedMapName): array => $this->buildMap($deletedMapName), $deletedMapNames),
        ]);

        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('kept_map')]));
        $previewCrawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        $this->assertSame($deletedMapNames, $this->readPreviewMapNames($previewCrawler, 'deleted'));
        $this->assertSame(
            $expectedConsequence,
            $previewCrawler->filterXPath('//section[h2[starts-with(normalize-space(.), "Cartes supprimées")]]/p')->text(),
        );
    }

    public function testPreviewDescribesTheChangesOfAModifiedMapWithoutAnySecret(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMapWithSecretObject('changed_map')]);
        $changedMap = $this->buildMapWithSecretObject('changed_map');
        $changedMap['default_zoom_level'] = 8;
        $changedMap['objects'][0]['query_params'] = ['api_key' => self::NEW_SECRET_API_KEY];

        $this->uploadConfigurationFile($client, $this->encodeMaps([$changedMap]));
        $previewCrawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        $this->assertSame(['changed_map'], $this->readPreviewMapNames($previewCrawler, 'modified'));
        $this->assertSame(
            ['niveau de zoom par défaut : 12 → 8', 'objet « Van » : paramètre « api_key » modifié'],
            $previewCrawler->filter('[data-preview-maps="modified"] [data-preview-map-changes] li')->each(static fn(Crawler $changeItem): string => $changeItem->text()),
        );

        $previewContent = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $previewContent);
        $this->assertStringNotContainsString(self::NEW_SECRET_API_KEY, $previewContent);
    }

    public function testConfirmationReplacesTheStoredConfiguration(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-12 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('removed_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([
            $this->buildMap('first_map'),
            $this->buildMapWithSecretObject('second_map'),
        ]));
        $previewCrawler = $client->followRedirect();

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin');
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="status"]',
            "La configuration importée a remplacé la configuration précédente : 2 cartes. L'état précédent est dans la sauvegarde « Avant import » du 12/12/2026 10:00:00.",
        );
        self::assertSelectorNotExists('p[role="alert"]');
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $this->assertStringContainsString('-before-import-1maps', $backupFileNames[0]);
        $this->assertStringContainsString('-import-2maps', $backupFileNames[1]);

        $this->assertSame(['first_map', 'second_map'], $this->fetchStoredMapNamesOrderedBy('name'));
        $rawQueryParameters = (string) $this->getDatabaseConnection()->fetchOne('SELECT query_parameters FROM geolocated_object_definition');
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $rawQueryParameters);
        $mapConfigurationExporter = static::getContainer()->get(MapConfigurationExporter::class);
        $this->assertInstanceOf(MapConfigurationExporter::class, $mapConfigurationExporter);
        $exportedJson = $mapConfigurationExporter->exportAsJson();
        $this->assertStringContainsString(self::SECRET_API_KEY, $exportedJson);
        $this->assertSame([], $this->findPendingImportFilePaths());

        $client->request('GET', self::PREVIEW_PATH);
        $this->assertRedirectedToTheConfigurationPageWithError($client, self::NO_PENDING_IMPORT_MESSAGE);
    }

    public function testTheAdministrationAddressOfAMapStaysValidAfterAnImport(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('fleet')]);
        $fleetIdBeforeImport = $this->fetchMapId('fleet');
        $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseIsSuccessful();
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('fleet', defaultLatitude: 45.764)]));
        $previewCrawler = $client->followRedirect();

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseRedirects('/admin');
        $this->assertNotSame($fleetIdBeforeImport, $this->fetchMapId('fleet'));
        $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseIsSuccessful();
    }

    public function testFileWithAnUnknownDayIsRefusedWithTheLocatedMessage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $mapWithUnknownDay = $this->buildMap('new_map') + ['time_ranges' => [['days' => ['Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']]];

        $crawler = $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('kept_map'), $mapWithUnknownDay]));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            ["Carte « new_map » (2e du fichier), time_ranges[0].days[0] : « Mondy » n'est pas un jour reconnu."],
            $crawler->filter('#configuration_import_configurationFile_error1')->each(static fn(Crawler $errorItem): string => $errorItem->text()),
        );
        $this->assertSame('true', $crawler->filter('#configuration_import_configurationFile')->attr('aria-invalid'));
        $this->assertCount(1, $crawler->filter('main [role="alert"]'));
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($crawler, 'Aperçu impossible', 1);
        $this->assertSame('#configuration_import_configurationFile', $crawler->filter('[data-form-error-summary] a')->attr('href'));
        $this->assertNothingIsWaitingForConfirmation($client);
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFileProvider(): iterable
    {
        yield 'malformed JSON' => ['[{"mapName": "car",}]', "fichier\u{202F}: Le fichier n'est pas un JSON valide\u{202F}: erreur de syntaxe"];
        yield 'empty file' => ['', 'Le fichier est vide. Choisissez un fichier exporté depuis cette page.'];
        yield 'empty list' => ['[]', 'fichier : Le fichier ne contient aucune carte.'];
        yield 'root object' => ['{"mapName": "car"}', 'fichier : La racine du fichier doit être un tableau de cartes.'];
        yield 'file over the size limit' => [str_repeat(' ', ConfigurationImportType::MAXIMUM_FILE_SIZE_IN_BYTES + 1), 'Le fichier dépasse la taille maximale de 1 Mo.'];
    }

    #[DataProvider('refusedFileProvider')]
    public function testRefusedFileAnswers422WithAClearMessage(string $fileContents, string $expectedMessage): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $this->uploadConfigurationFile($client, $fileContents);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString($expectedMessage, $crawler->filter('main')->text());
        $this->assertNothingIsWaitingForConfirmation($client);
    }

    public function testConfigurationPageShowsNoErrorSummaryBeforeASubmit(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/configuration');

        self::assertResponseIsSuccessful();
        $this->assertNoErrorSummary($crawler);
    }

    public function testFormWithoutFileIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $crawler = $client->request('GET', '/admin/configuration');

        $crawler = $client->submit($crawler->selectButton("Voir l'aperçu")->form());

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Choisissez un fichier JSON.', $crawler->filter('main')->text());
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($crawler, 'Aperçu impossible', 1);
    }

    public function testValuesInTheRefusedMessagesAreEscaped(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $mapWithHtmlDay = $this->buildMap('new_map') + ['time_ranges' => [['days' => ['<script>alert(1)</script>'], 'startTime' => '08:00', 'endTime' => '18:00']]];

        $crawler = $this->uploadConfigurationFile($client, $this->encodeMaps([$mapWithHtmlDay]));

        self::assertResponseStatusCodeSame(422);
        $this->assertStringNotContainsString('<script>alert(1)</script>', (string) $client->getResponse()->getContent());
        $this->assertStringContainsString('« <script>alert(1)</script> »', $crawler->filter('#configuration_import_configurationFile_error1')->text());
    }

    public function testWarningsAreShownInThePreviewAndEscaped(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $mapWithWarnings = $this->buildMap('new_map') + [
            '<b>color</b>' => 'red',
            'time_ranges' => [['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00']],
        ];

        $this->uploadConfigurationFile($client, $this->encodeMaps([$mapWithWarnings]));
        $previewCrawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        $warnings = $previewCrawler->filter('[data-import-warnings] li')->each(static fn(Crawler $warningItem): string => $warningItem->text());
        $this->assertContains("Carte « new_map » (1re du fichier), time_ranges[0] : les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d'une ancienne version du fichier d'exemple).", $warnings);
        $this->assertContains('Carte « new_map » (1re du fichier) : la clé « <b>color</b> » est inconnue et sera ignorée.', $warnings);
        $this->assertStringNotContainsString('<b>color</b>', (string) $client->getResponse()->getContent());
    }

    public function testWarningsAreShownAgainAfterTheConfirmation(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([
            $this->buildMap('first_map') + ['colour' => 'red'],
            $this->buildMap('second_map') + ['<b>size</b>' => 'big'],
        ]));
        $previewCrawler = $client->followRedirect();
        $previewWarnings = $previewCrawler->filter('[data-import-warnings] li')->each(static fn(Crawler $warningItem): string => $warningItem->text());
        $this->assertCount(2, $previewWarnings);

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseRedirects('/admin');
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            array_map(static fn(string $previewWarning): string => "Avertissement\u{202F}: " . $previewWarning, $previewWarnings),
            $listCrawler->filter('p[role="alert"]')->each(static fn(Crawler $flash): string => $flash->text()),
        );
        self::assertSelectorTextSame('p[role="status"]', "La configuration importée a remplacé la configuration précédente\u{202F}: 2 cartes.");
        $this->assertStringNotContainsString('<b>size</b>', (string) $client->getResponse()->getContent());
    }

    public function testStoredObjectThatCannotBeDecryptedIsNotedAndTheConfirmationStillReplacesIt(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMapWithSecretObject('broken_map')]);
        $this->alterStoredQueryParameters('Van');

        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('broken_map')]));
        $previewCrawler = $client->followRedirect();

        $this->assertSame(['broken_map'], $this->readPreviewMapNames($previewCrawler, 'modified'));
        self::assertSelectorTextSame('[data-import-notes] li', "carte « broken_map » : l'objet « Van » ne peut pas être déchiffré, la carte est comptée comme modifiée.");

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseRedirects('/admin');
        $this->assertSame(['broken_map'], $this->fetchStoredMapNamesOrderedBy('name'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="status"]', 'La configuration importée a remplacé la configuration précédente : 1 carte.');
        self::assertSelectorTextSame('p[role="alert"]', "Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (carte « broken_map », objet « Van »).");
    }

    public function testEveryObjectThatCannotBeDecryptedIsNamedAfterTheConfirmation(): void
    {
        $brokenMap = $this->buildMapWithSecretObject('broken_map');
        $brokenMap['objects'][] = ['name' => 'Truck'] + $brokenMap['objects'][0];
        $client = $this->createLoggedInAdministrationClientWithMaps([$brokenMap]);
        $this->alterStoredQueryParameters('Van');
        $this->alterStoredQueryParameters('Truck');
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', "Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (carte « broken_map », objet « Van » ; carte « broken_map », objet « Truck »).");
    }

    public function testConfirmationNamesTheNewestBackupWhenItAlreadyHoldsTheCurrentConfiguration(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-12 09:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $configurationBackupRecorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $configurationBackupRecorder);
        $manualRecordingResult = $configurationBackupRecorder->record(ConfigurationBackupReason::Manual);
        $this->assertNotNull($manualRecordingResult->backup);

        static::mockTime(new DateTimeImmutable('2026-12-12 10:00:00'));
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();
        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseRedirects('/admin');
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $this->assertSame($manualRecordingResult->backup->id . '.json.enc', $backupFileNames[0]);
        $this->assertStringContainsString('-import-1maps', $backupFileNames[1]);
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="status"]',
            "La configuration importée a remplacé la configuration précédente : 1 carte. L'état précédent est dans la sauvegarde « Manuel » du 12/12/2026 09:00:00.",
        );
    }

    public function testConfirmationOverAnEmptyConfigurationNamesNoBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseRedirects('/admin');
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertStringContainsString('-import-1maps', $backupFileNames[0]);
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="status"]', 'La configuration importée a remplacé la configuration précédente : 1 carte.');
        self::assertSelectorNotExists('p[role="alert"]');
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedTokenProvider(): iterable
    {
        yield 'no token' => [[]];
        yield 'forged token' => [['_token' => 'forged']];
    }

    /**
     * @param array<string, string> $postedTokenParameters
     */
    #[DataProvider('refusedTokenProvider')]
    public function testUploadWithoutAValidTokenIsRefused(array $postedTokenParameters): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $uploadedFile = $this->createUploadedFile($this->encodeMaps([$this->buildMap('new_map')]));

        $crawler = $client->request(
            'POST',
            '/admin/configuration/import',
            ['configuration_import' => $postedTokenParameters],
            ['configuration_import' => ['configurationFile' => $uploadedFile]],
        );

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(ExpiredFormMessage::TEXT, $crawler->filter('main')->text());
        $this->assertNothingIsWaitingForConfirmation($client);
    }

    /**
     * @param array<string, string> $postedTokenParameters
     */
    #[DataProvider('refusedTokenProvider')]
    public function testConfirmationWithoutAValidTokenIsRefused(array $postedTokenParameters): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();
        $pendingImportId = (string) $previewCrawler->filter('input[name="pendingConfigurationId"]')->attr('value');

        $client->request('POST', '/admin/configuration/import/confirm', $postedTokenParameters + ['pendingConfigurationId' => $pendingImportId]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::PREVIEW_PATH);
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', ExpiredFormMessage::TEXT);
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
    }

    public function testConfigurationChangedBetweenPreviewAndConfirmationIsNotReplaced(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();

        $this->storeMapConfigurations([$this->buildMap('map_created_meanwhile')]);
        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        $this->assertRedirectedToTheConfigurationPageWithError($client, "La configuration a changé depuis l'aperçu : déposez à nouveau le fichier.");
        $this->assertSame(['kept_map', 'map_created_meanwhile'], $this->fetchStoredMapNamesOrderedBy('name'));
        $this->assertSame([], $this->findPendingImportFilePaths());
        $this->assertSame([], $this->findBackupFileNames());
    }

    public function testFailureWhileStoringLogsNoMessageOfTheDriverAndKeepsTheConfiguration(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')], keepKernelBetweenRequests: true);
        $logger = new BufferingLogger();
        static::getContainer()->set('monolog.logger.configuration_backup', $logger);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();
        $this->makeEveryFlushFailWithALostConnection(sprintf(
            'An exception occurred while executing a query: INSERT INTO map_definition (name) VALUES (?) with params ["%s"]',
            self::SECRET_API_KEY,
        ));

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());

        self::assertResponseRedirects(self::PREVIEW_PATH);
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
        $errorMessages = [];
        foreach ($logger->cleanLogs() as [$loggedLevel, $loggedMessage]) {
            if (LogLevel::ERROR === $loggedLevel) {
                $errorMessages[] = $loggedMessage;
            }
        }
        $this->assertSame(
            ['Configuration import failed, nothing was replaced: Doctrine\DBAL\Exception\ConnectionException < Doctrine\DBAL\Driver\PDO\Exception < PDOException'],
            $errorMessages,
        );
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', "L'import a échoué : aucune modification n'a été enregistrée.");
    }

    public function testConfigurationChangedBetweenUploadAndPreviewIsNotPreviewed(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));

        $this->storeMapConfigurations([$this->buildMap('map_created_meanwhile')]);
        $client->request('GET', self::PREVIEW_PATH);

        $this->assertRedirectedToTheConfigurationPageWithError($client, 'La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        $this->assertSame([], $this->findPendingImportFilePaths());
    }

    public function testConfirmationOfAnOlderPreviewIsRefusedOnceAnotherFileIsUploaded(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('first_file_map')]));
        $firstPreviewCrawler = $client->followRedirect();
        $firstConfirmationForm = $firstPreviewCrawler->selectButton('Remplacer la configuration')->form();

        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('second_file_map')]));
        $this->assertCount(1, $this->findPendingImportFilePaths());
        $client->submit($firstConfirmationForm);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.');
        $this->assertSame(['second_file_map'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
    }

    public function testIdenticalFileOffersOnlyToGoBack(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('fleet')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('fleet')]));
        self::assertResponseRedirects(self::PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-import-identical]', 'Ce fichier est identique à la configuration actuelle : rien à importer.');
        $this->assertCount(0, $previewCrawler->selectButton('Remplacer la configuration'));
        $this->assertCount(0, $previewCrawler->filter('p[role="note"]'));
        $this->assertCount(1, $previewCrawler->filter('main form button'));
        $this->assertCount(1, $previewCrawler->selectButton('Retour'));
        $this->assertCount(1, $this->findPendingImportFilePaths());

        $client->submit($previewCrawler->selectButton('Retour')->form());

        self::assertResponseRedirects('/admin/configuration');
        $this->assertSame([], $this->findPendingImportFilePaths());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function warnedMapEqualToTheStoredMapProvider(): iterable
    {
        $storedMap = [
            'mapName' => 'fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => 600,
            'objects' => [],
        ];

        yield 'unknown key' => [
            $storedMap + ['colour' => 'red'],
            'Carte « fleet » (1re du fichier) : la clé « colour » est inconnue et sera ignorée.',
        ];

        $mapWithoutRefreshInterval = $storedMap;
        unset($mapWithoutRefreshInterval['refresh_interval']);
        yield 'missing value replaced by its default' => [
            $mapWithoutRefreshInterval,
            "Carte « fleet » (1re du fichier), refresh_interval : valeur absente, la valeur par défaut 5000 ms est appliquée.",
        ];
    }

    /**
     * @param array<string, mixed> $warnedMap
     */
    #[DataProvider('warnedMapEqualToTheStoredMapProvider')]
    public function testIdenticalFileStillListsItsWarnings(array $warnedMap, string $expectedWarning): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('fleet')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$warnedMap]));
        self::assertResponseRedirects(self::PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-import-identical]', 'Ce fichier est identique à la configuration actuelle : rien à importer.');
        $warnings = $previewCrawler->filter('[data-import-warnings] li')->each(static fn(Crawler $warningItem): string => $warningItem->text());
        $this->assertSame([$expectedWarning], $warnings);
        $this->assertCount(0, $previewCrawler->filter('[data-preview-maps], [data-unchanged-map-count]'));
        $this->assertCount(1, $previewCrawler->filter('main form button'));
        $this->assertCount(1, $previewCrawler->selectButton('Retour'));
    }

    public function testCancellationDeletesThePendingFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMapWithSecretObject('new_map')]));
        $previewCrawler = $client->followRedirect();

        $client->submit($previewCrawler->selectButton('Annuler')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/configuration');
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="status"]', "L'import a été annulé : la configuration n'a pas changé.");
        $this->assertNothingIsWaitingForConfirmation($client);
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
    }

    public function testCancellationWithoutAValidTokenKeepsThePendingFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));

        $client->request('POST', '/admin/configuration/import/cancel', ['_token' => 'forged']);

        self::assertResponseRedirects(self::PREVIEW_PATH);
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', ExpiredFormMessage::TEXT);
        $this->assertCount(1, $this->findPendingImportFilePaths());
    }

    public function testPendingFileOlderThanOneHourIsNotPreviewed(): void
    {
        $clock = static::mockTime();
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $pendingImportFilePaths = $this->findPendingImportFilePaths();
        $this->assertCount(1, $pendingImportFilePaths);
        touch($pendingImportFilePaths[0], $clock->now()->getTimestamp() - PendingConfigurationImportStore::MAXIMUM_AGE_IN_SECONDS - 1);

        $client->request('GET', self::PREVIEW_PATH);

        $this->assertRedirectedToTheConfigurationPageWithError($client, self::NO_PENDING_IMPORT_MESSAGE);
        $this->assertSame([], $this->findPendingImportFilePaths());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function refusalOfThePendingFileProvider(): iterable
    {
        yield 'at the preview' => [false];
        yield 'at the confirmation' => [true];
    }

    #[DataProvider('refusalOfThePendingFileProvider')]
    public function testPendingFileRefusedByTheValidationIsDiscardedAndChangesNothing(bool $refusedAtTheConfirmation): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();
        $this->replacePendingImportFileContents($this->encodeMaps([['default_zoom_level' => 'far'] + $this->buildMap('new_map')]));

        if ($refusedAtTheConfirmation) {
            $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());
        } else {
            $client->request('GET', self::PREVIEW_PATH);
        }

        $this->assertRedirectedToTheConfigurationPageWithError($client, 'Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.');
        $this->assertNothingIsWaitingForConfirmation($client);
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
        $this->assertSame([], $this->findBackupFileNames());
    }

    public function testConfirmationAfterCancellationIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMap('kept_map')]);
        $this->uploadConfigurationFile($client, $this->encodeMaps([$this->buildMap('new_map')]));
        $previewCrawler = $client->followRedirect();
        $confirmationForm = $previewCrawler->selectButton('Remplacer la configuration')->form();
        $client->submit($previewCrawler->selectButton('Annuler')->form());

        $client->submit($confirmationForm);

        $this->assertRedirectedToTheConfigurationPageWithError($client, self::NO_PENDING_IMPORT_MESSAGE);
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('name'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function protectedRequestProvider(): iterable
    {
        yield 'POST import' => ['POST', '/admin/configuration/import'];
        yield 'GET preview' => ['GET', '/admin/configuration/import/preview'];
        yield 'POST confirm' => ['POST', '/admin/configuration/import/confirm'];
        yield 'POST cancel' => ['POST', '/admin/configuration/import/cancel'];
    }

    #[DataProvider('protectedRequestProvider')]
    public function testAnonymousVisitorIsSentToTheLoginPage(string $httpMethod, string $path): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request($httpMethod, $path);

        self::assertResponseRedirects('/admin/login');
    }

    #[DataProvider('protectedRequestProvider')]
    public function testJsonModeAnswersNotFound(string $httpMethod, string $path): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
    }

    private function uploadConfigurationFile(KernelBrowser $client, string $fileContents): Crawler
    {
        $crawler = $client->request('GET', '/admin/configuration');
        $importForm = $crawler->selectButton("Voir l'aperçu")->form();
        $configurationFileField = $importForm['configuration_import[configurationFile]'];
        $this->assertInstanceOf(FileFormField::class, $configurationFileField);
        $configurationFileField->upload($this->writeTemporaryFile($fileContents));

        return $client->submit($importForm);
    }

    private function createUploadedFile(string $fileContents): UploadedFile
    {
        return new UploadedFile($this->writeTemporaryFile($fileContents), 'configuration.json', 'application/json', null, true);
    }

    private function writeTemporaryFile(string $fileContents): string
    {
        $uploadDirectory = $this->getTemporarySqliteDirectory() . '/uploads';
        if (!is_dir($uploadDirectory)) {
            mkdir($uploadDirectory);
        }

        $filePath = $uploadDirectory . '/' . uniqid('configuration_', true) . '.json';
        file_put_contents($filePath, $fileContents);

        return $filePath;
    }

    private function assertRedirectedToTheConfigurationPageWithError(KernelBrowser $client, string $expectedErrorMessage): void
    {
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/configuration');
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', $expectedErrorMessage);
    }

    private function assertNothingIsWaitingForConfirmation(KernelBrowser $client): void
    {
        $this->assertSame([], $this->findPendingImportFilePaths());

        $client->request('GET', self::PREVIEW_PATH);
        $this->assertRedirectedToTheConfigurationPageWithError($client, self::NO_PENDING_IMPORT_MESSAGE);
    }

    /**
     * @return list<string>
     */
    private function findPendingImportFilePaths(): array
    {
        $pendingImportFilePaths = glob($this->getTemporarySqliteDirectory() . '/pending-imports/*');
        $this->assertIsArray($pendingImportFilePaths);

        return $pendingImportFilePaths;
    }

    private function replacePendingImportFileContents(string $fileContents): void
    {
        $pendingImportFilePaths = $this->findPendingImportFilePaths();
        $this->assertCount(1, $pendingImportFilePaths);
        $pendingImportStore = static::getContainer()->get(PendingConfigurationImportStore::class);
        $this->assertInstanceOf(PendingConfigurationImportStore::class, $pendingImportStore);
        $otherPendingImportId = $pendingImportStore->save($fileContents);

        rename($this->getTemporarySqliteDirectory() . '/pending-imports/' . $otherPendingImportId . '.json.enc', $pendingImportFilePaths[0]);
    }

    private function readSessionFileContents(KernelBrowser $client): string
    {
        $sessionId = $client->getRequest()->getSession()->getId();
        $sessionDirectory = $client->getKernel()->getCacheDir() . '/sessions';
        $sessionFilePath = $sessionDirectory . '/' . $sessionId . '.mocksess';
        $this->assertFileExists($sessionFilePath);

        return (string) file_get_contents($sessionFilePath);
    }

    /**
     * @return list<string>
     */
    private function readPreviewMapNames(Crawler $previewCrawler, string $previewCategory): array
    {
        return $previewCrawler
            ->filter(sprintf('[data-preview-maps="%s"] [data-preview-map-name]', $previewCategory))
            ->each(static fn(Crawler $mapNameItem): string => $mapNameItem->text());
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function encodeMaps(array $pivotMapConfigurations): string
    {
        return json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMap(string $mapName, float $defaultLatitude = 48.8575): array
    {
        return [
            'mapName' => $mapName,
            'default_latitude' => $defaultLatitude,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => 600,
            'objects' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMapWithSecretObject(string $mapName): array
    {
        $map = $this->buildMap($mapName);
        $map['objects'] = [
            ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
        ];

        return $map;
    }
}
