<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AdministrationUnknownMapPageTest extends WebTestCase
{
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function addressOfAMapProvider(): iterable
    {
        yield 'settings' => ['/admin/maps/unknown/edit'];
        yield 'time rules' => ['/admin/maps/unknown/time-rules'];
        yield 'closing' => ['/admin/maps/unknown/close'];
        yield 'reopening' => ['/admin/maps/unknown/reopen'];
        yield 'deletion' => ['/admin/maps/unknown/delete'];
        yield 'source states' => ['/admin/maps/unknown/source-states'];
        yield 'objects' => ['/admin/maps/unknown/objects'];
        yield 'new object' => ['/admin/maps/unknown/objects/new'];
        yield 'edition of an object' => ['/admin/maps/unknown/objects/1/edit'];
        yield 'deletion of an object' => ['/admin/maps/unknown/objects/1/delete'];
    }

    #[DataProvider('addressOfAMapProvider')]
    public function testEveryPageOfAnUnknownMapShowsTheUnknownMapPage(string $path): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'enable_sandbox' => true]]]]);

        $client->request('GET', $path);

        self::assertResponseStatusCodeSame(404);
        self::assertPageTitleSame('Carte introuvable — geoloc-map');
        self::assertSelectorTextSame('main h1', 'Carte introuvable');
        self::assertSelectorExists('header.app-header nav[aria-label="Administration"] a[aria-current="page"]');
    }

    public function testSourceTestOfAnUnknownMapKeepsTheGenericNotFoundPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'enable_sandbox' => true]]]]);
        $objectFormPage = $client->request('GET', '/admin/maps/fleet/objects/new');
        $submittedFormValues = $objectFormPage->selectButton("Créer l'objet")->form()->getPhpValues();

        foreach (['/admin/maps/unknown/objects/source-test', '/admin/maps/unknown/objects/1/source-test'] as $sourceTestPath) {
            $client->request('POST', $sourceTestPath, $submittedFormValues);

            self::assertResponseStatusCodeSame(404);
            self::assertSelectorTextSame('main h1', 'Page introuvable');
        }
    }

    public function testFlashMessageWaitingInTheSessionSurvivesTheBackgroundRefreshOfADeletedMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet'], ['mapName' => 'trucks']]);
        $deletionPage = $client->request('GET', '/admin/maps/fleet/delete');
        $client->submit($deletionPage->selectButton('Supprimer la carte')->form());
        self::assertResponseRedirects('/admin', 303);

        $client->request('GET', '/admin/maps/fleet/source-states');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorNotExists('.flash-message');

        $nextPage = $client->request('GET', '/admin/maps/trucks/objects');
        $flashMessageTexts = $nextPage->filter('.flash-message')->each(static fn ($flashMessageParagraph): string => $flashMessageParagraph->text());
        $this->assertCount(1, $flashMessageTexts);
        $this->assertStringStartsWith("La carte «\u{202F}fleet\u{202F}» a été supprimée.", $flashMessageTexts[0]);
    }

    public function testUnknownMapIsNotLoggedAsAnError(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']], keepKernelBetweenRequests: true);
        $requestLogger = static::getContainer()->get('monolog.logger.request');
        $this->assertInstanceOf(Logger::class, $requestLogger);
        $requestLogHandler = new TestHandler(Level::Notice);
        $requestLogger->pushHandler($requestLogHandler);

        $client->request('GET', '/admin/maps/unknown/source-states');

        self::assertResponseStatusCodeSame(404);
        $this->assertSame([], $requestLogHandler->getRecords());
    }
}
