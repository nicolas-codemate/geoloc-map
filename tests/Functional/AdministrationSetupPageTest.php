<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Enum\DatabaseConfigurationState;
use App\Security\AdministrationSetupSession;
use App\Service\AdministrationSetupToken;
use App\Service\ConfigurationBackupStore;
use App\Service\DatabaseConfigurationStateResolver;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class AdministrationSetupPageTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SETUP_PATH = '/admin/setup';

    private const string SUBMIT_BUTTON_LABEL = 'Enregistrer la configuration';

    private const string FIRST_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string SECOND_KEY = 'qsOtqcKsJ16aF-aRxXD7qZ9_1twHxbwf8n6UYbQINXM';

    private const string NEW_PASSWORD = 'un mot de passe assez long';

    private const string KEY_NOT_SAVED_SENTENCE = "La clé de chiffrement affichée précédemment n'a pas été enregistrée";

    private const string KEY_SAVED_SENTENCE = 'La clé affichée précédemment est enregistrée';

    private string $setupToken;

    private TestHandler $administrationLogHandler;

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testNewInstallationSavesTheShownKeyAndThePasswordThenLogsIn(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);

        $shownKey = $this->readShownKey($client);
        self::assertSelectorTextContains('[data-generated-encryption-key]', 'les sauvegardes envoyées hors du serveur ne pourront pas être déchiffrées');
        self::assertSelectorTextContains('[data-generated-encryption-key]', "La clé n'est pas encore enregistrée");
        self::assertSelectorExists('[data-controller="copy-text text-download"][data-text-download-file-name-value="geoloc-map-encryption-key.txt"]');
        $this->assertSetupFormFields($client, ['encryptionKeyCopied', 'password']);
        $this->assertStringNotContainsString($this->setupToken, (string) $client->getResponse()->getContent());
        $this->assertTrue($this->getClientSession($client)->has(AdministrationSetupSession::PENDING_SETUP_ATTRIBUTE_NAME));

        $this->submitSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);

        self::assertResponseRedirects('/admin', 303);
        $this->assertFalse($this->getClientSession($client)->has(AdministrationSetupSession::PENDING_SETUP_ATTRIBUTE_NAME));
        $this->assertFalse($this->getClientSession($client)->has(AdministrationSetupSession::PROOF_ATTRIBUTE_NAME));
        $this->assertSame($shownKey . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(0o600, fileperms($this->getEncryptionKeyFilePath()) & 0o777);
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
        $this->assertFileDoesNotExist($this->getTemporarySqliteDirectory() . '/' . AdministrationSetupToken::TOKEN_HASH_FILE_NAME);

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-flash-type="success"]', "La configuration de l'administration est enregistrée.");

        $client->request('GET', self::SETUP_PATH);
        self::assertResponseStatusCodeSame(404);

        $this->assertTrue($this->administrationLogHandler->hasInfoThatContains('Administration configured.'));
        $this->assertTrue($this->administrationLogHandler->hasInfoThatContains('Administrator logged in.'));
        $this->assertLogsHoldNoSecret([$shownKey, self::NEW_PASSWORD, $this->setupToken]);
    }

    public function testSecondSubmissionAfterSuccessAnswersNotFound(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $setupForm = $this->fillSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);
        $client->submit($setupForm);
        self::assertResponseRedirects('/admin', 303);

        $client->submit($setupForm);

        self::assertResponseStatusCodeSame(404);
    }

    public function testKeyFileWithoutHashAsksThePasswordOnly(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->writeEncryptionKeyFile(self::FIRST_KEY . "\n");
        $this->openSetupPage($client);

        self::assertSelectorNotExists('[data-generated-encryption-key]');
        $this->assertSetupFormFields($client, ['password']);

        $this->submitSetupForm($client, password: self::NEW_PASSWORD);

        self::assertResponseRedirects('/admin', 303);
        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testHashWithoutKeySavesTheKeyOnlyAndSendsToTheLoginPage(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        $this->openSetupPage($client);

        $shownKey = $this->readShownKey($client);
        $this->assertSetupFormFields($client, ['encryptionKeyCopied']);

        $this->submitSetupForm($client, encryptionKeyCopied: true);

        self::assertResponseRedirects('/admin/login', 303);
        $this->assertSame($shownKey . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $client->followRedirect();
        self::assertSelectorTextContains('[data-flash-type="success"]', 'La clé de chiffrement est enregistrée.');

        $client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');

        $client->request('GET', self::SETUP_PATH);
        self::assertResponseStatusCodeSame(404);
    }

    public function testEveryPageOfTheSessionShowsTheSameKeyAndThatKeyIsSaved(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $firstShownKey = $this->readShownKey($client);

        $client->request('GET', self::SETUP_PATH);
        $this->assertSame($firstShownKey, $this->readShownKey($client));

        $this->submitSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);

        $this->assertSame($firstShownKey . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
    }

    public function testUncheckedBoxIsRefusedWithTheSameKeyAndNothingWritten(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $shownKey = $this->readShownKey($client);

        $this->submitSetupForm($client, encryptionKeyCopied: false, password: self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.error-summary', 'Cochez la case une fois la clé copiée en lieu sûr.');
        $this->assertSame($shownKey, $this->readShownKey($client));
        $this->assertNothingWritten();
    }

    public function testMismatchedOrShortPasswordsAreRefusedWithTheSameKey(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $shownKey = $this->readShownKey($client);

        $refusedPasswords = [
            'mismatched' => [self::NEW_PASSWORD, self::NEW_PASSWORD . 'x', 'Les deux mots de passe ne correspondent pas.'],
            'short' => ['onze carac.', 'onze carac.', 'Le mot de passe doit compter au moins 12 caractères.'],
            'empty' => ['', '', 'Saisissez un mot de passe.'],
        ];
        foreach ($refusedPasswords as $case => [$password, $passwordConfirmation, $expectedError]) {
            $setupForm = $this->fillSetupForm($client, encryptionKeyCopied: true, password: $password);
            $setupForm['administration_setup[password][second]'] = $passwordConfirmation;
            $client->submit($setupForm);

            self::assertResponseStatusCodeSame(422, $case);
            self::assertSelectorTextContains('.error-summary', $expectedError, $case);
            self::assertSelectorExists('#administration_setup_password_first[aria-invalid="true"]', $case);
            $this->assertSame($shownKey, $this->readShownKey($client), $case);
        }

        $this->assertNothingWritten();
    }

    public function testExistingEncryptedValuesAskTheirKeyAndRefuseAnotherOne(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->writeEncryptionKeyFile(self::FIRST_KEY . "\n");
        $this->storeMapConfigurations([['mapName' => 'delivery_van', 'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => 'secret-api-key-4f9c2b']]]]]);
        $this->removeEncryptionKeyFile();
        $this->openSetupPage($client);

        self::assertSelectorNotExists('[data-generated-encryption-key]');
        $this->assertSetupFormFields($client, ['existingEncryptionKey', 'password']);

        $this->submitSetupForm($client, existingEncryptionKey: self::SECOND_KEY, password: self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.error-summary', 'Cette clé ne déchiffre pas les données déjà enregistrées.');
        self::assertSelectorExists('#administration_setup_existingEncryptionKey[aria-invalid="true"]');
        $this->assertNothingWritten();

        $this->submitSetupForm($client, existingEncryptionKey: 'not a key', password: self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.error-summary', "Cette clé n'est pas valide.");
        $this->assertNothingWritten();

        $this->submitSetupForm($client, existingEncryptionKey: ' ' . self::FIRST_KEY . ' ', password: self::NEW_PASSWORD);

        self::assertResponseRedirects('/admin', 303);
        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertLogsHoldNoSecret([self::FIRST_KEY, self::SECOND_KEY, self::NEW_PASSWORD]);
    }

    public function testBackupFileWithoutEncryptedValueAsksTheExistingKey(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->storeBackupUnderKey(self::FIRST_KEY);
        $this->openSetupPage($client);

        $this->assertSetupFormFields($client, ['existingEncryptionKey', 'password']);
    }

    public function testBackupsOfTwoSuccessiveKeysAcceptTheCurrentKey(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        $this->storeBackupUnderKey(self::FIRST_KEY);
        $this->storeBackupUnderKey(self::SECOND_KEY);
        $this->openSetupPage($client);
        $this->assertSetupFormFields($client, ['existingEncryptionKey']);

        $this->submitSetupForm($client, existingEncryptionKey: self::SECOND_KEY);

        self::assertResponseRedirects('/admin/login', 303);
        $this->assertSame(self::SECOND_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
    }

    public function testFailedHashInsertThenRetryShowsTheSameKeyAsSavedAndAsksThePasswordOnly(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $shownKey = $this->readShownKey($client);
        $this->getDatabaseConnection()->executeStatement('ALTER TABLE administrator_password RENAME TO hidden_administrator_password');

        $this->submitSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-setup-notices]', 'La clé de chiffrement est enregistrée, mais pas le mot de passe.');
        self::assertSelectorTextNotContains('[data-setup-notices]', self::KEY_NOT_SAVED_SENTENCE);
        $this->assertSame($shownKey . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame($shownKey, $this->readShownKey($client));
        self::assertSelectorTextContains('[data-generated-encryption-key]', self::KEY_SAVED_SENTENCE);
        $this->assertSetupFormFields($client, ['password']);

        $this->getDatabaseConnection()->executeStatement('ALTER TABLE hidden_administrator_password RENAME TO administrator_password');
        $client->request('GET', self::SETUP_PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-setup-notices]');
        $this->assertSame($shownKey, $this->readShownKey($client));
        self::assertSelectorTextContains('[data-generated-encryption-key]', self::KEY_SAVED_SENTENCE);
        $this->assertSetupFormFields($client, ['password']);

        $this->submitSetupForm($client, password: self::NEW_PASSWORD);

        self::assertResponseRedirects('/admin', 303);
        $this->assertSame($shownKey . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
    }

    public function testKeySavedFromAnotherBrowserIsReportedAndTheFormAsksWhatRemains(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $setupForm = $this->fillSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);

        $this->writeEncryptionKeyFile(self::FIRST_KEY . "\n");
        $client->submit($setupForm);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-setup-notices]', "La configuration a changé depuis l'affichage de cette page.");
        self::assertSelectorTextContains('[data-setup-notices]', self::KEY_NOT_SAVED_SENTENCE);
        self::assertSelectorNotExists('[data-generated-encryption-key]');
        $this->assertSetupFormFields($client, ['password']);
        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(0, $this->countRows('administrator_password'));

        $client->request('GET', self::SETUP_PATH);
        self::assertSelectorNotExists('[data-setup-notices]');

        $this->submitSetupForm($client, password: self::NEW_PASSWORD);
        self::assertResponseRedirects('/admin', 303);
    }

    public function testPasswordSavedFromAnotherBrowserKeepsTheShownKeyAndAsksItAlone(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $shownKey = $this->readShownKey($client);
        $setupForm = $this->fillSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);

        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        $client->submit($setupForm);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-setup-notices]', "La configuration a changé depuis l'affichage de cette page.");
        self::assertSelectorTextNotContains('[data-setup-notices]', self::KEY_NOT_SAVED_SENTENCE);
        $this->assertSame($shownKey, $this->readShownKey($client));
        $this->assertSetupFormFields($client, ['encryptionKeyCopied']);
        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());

        $this->submitSetupForm($client, encryptionKeyCopied: true);

        self::assertResponseRedirects('/admin/login', 303);
        $this->assertSame($shownKey . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
    }

    public function testReloadAfterAKeyWasSavedElsewhereReportsTheShownKeyAsNotSaved(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);

        $this->writeEncryptionKeyFile(self::FIRST_KEY . "\n");
        $client->request('GET', self::SETUP_PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-setup-notices]', self::KEY_NOT_SAVED_SENTENCE);
        self::assertSelectorNotExists('[data-generated-encryption-key]');
        $this->assertSetupFormFields($client, ['password']);
    }

    public function testKeyFileThatHoldsNoUsableKeyIsExplainedAndNeverReplaced(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client);
        $setupForm = $this->fillSetupForm($client, encryptionKeyCopied: true, password: self::NEW_PASSWORD);

        $this->writeEncryptionKeyFile("not a key\n");
        $client->submit($setupForm);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-setup-notices]', "La configuration a changé depuis l'affichage de cette page.");
        self::assertSelectorTextContains('[data-unusable-encryption-key-file]', 'ne contient pas de clé utilisable');
        self::assertSelectorNotExists('[data-generated-encryption-key]');
        $this->assertCount(0, $client->getCrawler()->selectButton(self::SUBMIT_BUTTON_LABEL));
        $this->assertSame("not a key\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(0, $this->countRows('administrator_password'));

        $client->request('GET', self::SETUP_PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-unusable-encryption-key-file]');
        $this->assertCount(0, $client->getCrawler()->selectButton(self::SUBMIT_BUTTON_LABEL));
    }

    private function createNotConfiguredClient(): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $this->removeEncryptionKeyEnvironmentValue();
        $client = static::createClient();
        // The kernel keeps its services between requests, like a worker, so the log handler of a test sees every request.
        $client->disableReboot();
        $this->createDatabaseSchema($client->getKernel());

        $administrationLogger = static::getContainer()->get('monolog.logger.admin_authentication');
        $this->assertInstanceOf(Logger::class, $administrationLogger);
        $this->administrationLogHandler = new TestHandler();
        $administrationLogger->pushHandler($this->administrationLogHandler);

        return $client;
    }

    private function openSetupPage(KernelBrowser $client): void
    {
        $administrationSetupToken = static::getContainer()->get(AdministrationSetupToken::class);
        $this->assertInstanceOf(AdministrationSetupToken::class, $administrationSetupToken);
        $this->setupToken = $administrationSetupToken->generate();

        $client->request('GET', self::SETUP_PATH . '?token=' . $this->setupToken);
        self::assertResponseRedirects(self::SETUP_PATH, 303);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function readShownKey(KernelBrowser $client): string
    {
        $shownKey = $client->getCrawler()->filter('#generated-encryption-key')->attr('value');
        $this->assertIsString($shownKey);
        $this->assertSame(43, strlen($shownKey));

        return $shownKey;
    }

    /**
     * @param list<string> $expectedFieldNames
     */
    private function assertSetupFormFields(KernelBrowser $client, array $expectedFieldNames): void
    {
        $fieldNames = [];
        foreach (array_keys($client->getCrawler()->selectButton(self::SUBMIT_BUTTON_LABEL)->form()->all()) as $fieldName) {
            if (1 === preg_match('/^administration_setup\[(\w+)\]/', $fieldName, $fieldNameParts) && '_token' !== $fieldNameParts[1]) {
                $fieldNames[] = $fieldNameParts[1];
            }
        }

        $this->assertSame($expectedFieldNames, array_values(array_unique($fieldNames)));
    }

    private function fillSetupForm(KernelBrowser $client, ?bool $encryptionKeyCopied = null, ?string $existingEncryptionKey = null, ?string $password = null): Form
    {
        $setupForm = $client->getCrawler()->selectButton(self::SUBMIT_BUTTON_LABEL)->form();

        if (null !== $encryptionKeyCopied) {
            $encryptionKeyCopiedCheckbox = $setupForm['administration_setup[encryptionKeyCopied]'];
            $this->assertInstanceOf(ChoiceFormField::class, $encryptionKeyCopiedCheckbox);
            if ($encryptionKeyCopied) {
                $encryptionKeyCopiedCheckbox->tick();
            } else {
                $encryptionKeyCopiedCheckbox->untick();
            }
        }
        if (null !== $existingEncryptionKey) {
            $setupForm['administration_setup[existingEncryptionKey]'] = $existingEncryptionKey;
        }
        if (null !== $password) {
            $setupForm['administration_setup[password][first]'] = $password;
            $setupForm['administration_setup[password][second]'] = $password;
        }

        return $setupForm;
    }

    private function submitSetupForm(KernelBrowser $client, ?bool $encryptionKeyCopied = null, ?string $existingEncryptionKey = null, ?string $password = null): void
    {
        $client->submit($this->fillSetupForm($client, $encryptionKeyCopied, $existingEncryptionKey, $password));
    }

    private function storeBackupUnderKey(string $encryptionKey): void
    {
        $this->writeEncryptionKeyFile($encryptionKey . "\n");

        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);
        $configurationBackupStore->runExclusively(static fn () => $configurationBackupStore->write('[]', ConfigurationBackupReason::Manual, 0));

        $this->removeEncryptionKeyFile();
    }

    private function assertNothingWritten(): void
    {
        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
        $this->assertSame(0, $this->countRows('administrator_password'));
    }

    /**
     * @param list<string> $secrets
     */
    private function assertLogsHoldNoSecret(array $secrets): void
    {
        $serializedLogRecords = serialize(array_map(
            static fn ($logRecord): array => [$logRecord->message, $logRecord->context, $logRecord->extra],
            $this->administrationLogHandler->getRecords(),
        ));

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $serializedLogRecords);
        }
    }

    private function getClientSession(KernelBrowser $client): SessionInterface
    {
        $session = $client->getSession();
        $this->assertNotNull($session);

        return $session;
    }

    private function getStateResolver(): DatabaseConfigurationStateResolver
    {
        $databaseConfigurationStateResolver = static::getContainer()->get(DatabaseConfigurationStateResolver::class);
        $this->assertInstanceOf(DatabaseConfigurationStateResolver::class, $databaseConfigurationStateResolver);

        return $databaseConfigurationStateResolver;
    }
}
