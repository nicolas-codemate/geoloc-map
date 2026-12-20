<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Exception\UnreadableDatabaseException;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AdministrationUnreadableDatabaseTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const array ADMINISTRATION_PATHS = ['/admin', '/admin/login', '/admin/unknown'];

    private string $databaseFilePath;

    private KernelBrowser $client;

    private TestHandler $requestLogHandler;

    protected function setUp(): void
    {
        $this->databaseFilePath = $this->useTemporarySqliteDatabase('database') . '/geoloc-map.sqlite';
        $this->replaceAdminPasswordHashEnvironmentValue('');
        file_put_contents($this->databaseFilePath, str_repeat('not a SQLite base ', 300));

        $this->client = static::createClient();
        $this->client->disableReboot();

        $requestLogger = static::getContainer()->get('monolog.logger.request');
        $this->assertInstanceOf(Logger::class, $requestLogger);
        $this->requestLogHandler = new TestHandler();
        $requestLogger->pushHandler($this->requestLogHandler);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testBaseFileThatIsNotASqliteBaseWithoutHashInTheVariableAnswersAServerErrorOnEveryAdministrationPath(): void
    {
        foreach (self::ADMINISTRATION_PATHS as $administrationPath) {
            $this->client->request('GET', $administrationPath);

            self::assertResponseStatusCodeSame(500, $administrationPath);
        }
    }

    public function testBaseFileThatIsNotASqliteBaseIsLoggedByItsPathWithoutTheDriverMessage(): void
    {
        foreach (self::ADMINISTRATION_PATHS as $administrationPath) {
            $this->client->request('GET', $administrationPath);
        }

        $criticalRecords = array_values(array_filter(
            $this->requestLogHandler->getRecords(),
            static fn (LogRecord $loggedRecord): bool => Level::Critical === $loggedRecord->level,
        ));
        $this->assertCount(count(self::ADMINISTRATION_PATHS), $criticalRecords);
        foreach ($criticalRecords as $criticalRecord) {
            $this->assertStringContainsString(UnreadableDatabaseException::class, $criticalRecord->message);
            $this->assertStringContainsString(sprintf('The database "%s" cannot be read:', $this->databaseFilePath), $criticalRecord->message);
        }

        $productionLogLines = $this->formatAsProductionLogLines($criticalRecords);
        $this->assertStringNotContainsString('SQLSTATE', $productionLogLines);
        $this->assertStringNotContainsString('file is not a database', $productionLogLines);
        $this->assertStringNotContainsString('"previous"', $productionLogLines);
    }

    /**
     * The production log is written with monolog.formatter.json, a JsonFormatter with its default options, which writes the whole chain of previous exceptions.
     *
     * @param list<LogRecord> $loggedRecords
     */
    private function formatAsProductionLogLines(array $loggedRecords): string
    {
        $productionFormatter = new JsonFormatter();

        return implode('', array_map(
            static fn (LogRecord $loggedRecord): string => $productionFormatter->format($loggedRecord),
            $loggedRecords,
        ));
    }
}
