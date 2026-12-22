<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\ConfigurationBackupReason;
use App\Model\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DomCrawler\Field\FileFormField;

/**
 * For WebTestCase classes that also use TemporarySqliteDatabaseTrait: replaces every stored map as an administrator does.
 */
trait ConfigurationReplacementTrait
{
    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function importThroughTheAdministration(KernelBrowser $client, array $pivotMapConfigurations): void
    {
        $crawler = $client->request('GET', '/admin/configuration');
        $importForm = $crawler->selectButton("Voir l'aperçu")->form();
        $configurationFileField = $importForm['configuration_import[configurationFile]'];
        $this->assertInstanceOf(FileFormField::class, $configurationFileField);
        $configurationFileField->upload($this->writeConfigurationFile($pivotMapConfigurations));
        $client->submit($importForm);
        self::assertResponseRedirects('/admin/configuration/import/preview');

        $previewCrawler = $client->followRedirect();
        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());
        self::assertResponseRedirects('/admin');
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function importThroughTheConsole(KernelBrowser $client, array $pivotMapConfigurations): void
    {
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);
        $commandOutput = new BufferedOutput();

        $exitCode = $application->run(
            new ArrayInput(['command' => 'app:configuration:import', 'file-path' => $this->writeConfigurationFile($pivotMapConfigurations)]),
            $commandOutput,
        );

        $this->assertSame(0, $exitCode, $commandOutput->fetch());
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function restoreABackupThroughTheAdministration(KernelBrowser $client, array $pivotMapConfigurations): void
    {
        $backupStore = $this->getService(ConfigurationBackupStore::class);
        $plainConfigurationJson = json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR);
        $backup = $backupStore->runExclusively(
            static fn (): ConfigurationBackup => $backupStore->write($plainConfigurationJson, ConfigurationBackupReason::Manual, count($pivotMapConfigurations)),
        );

        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());
        self::assertResponseRedirects('/admin/backups');
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function writeConfigurationFile(array $pivotMapConfigurations): string
    {
        $uploadDirectory = $this->getTemporarySqliteDirectory() . '/uploads';
        if (!is_dir($uploadDirectory)) {
            mkdir($uploadDirectory);
        }

        $filePath = $uploadDirectory . '/' . uniqid('configuration_', true) . '.json';
        file_put_contents($filePath, json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR));

        return $filePath;
    }
}
