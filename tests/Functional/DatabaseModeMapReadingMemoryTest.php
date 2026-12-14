<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\MapConfigBuilder;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use ReflectionObject;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class DatabaseModeMapReadingMemoryTest extends WebTestCase
{
    use DeliveryVanMapTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-0c6e1d';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testTheWorkerKeepsNothingOfAMapRenamedThenDeletedFromTheAdministration(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY, 'fleet')],
            keepKernelBetweenRequests: true,
        );
        $builder = static::getContainer()->get(MapConfigBuilder::class);
        $this->assertInstanceOf(MapConfigBuilder::class, $builder);

        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();
        $this->assertSame([], $this->readEntriesKeptByTheBuilder($builder));

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $editForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'renamed']);
        $editForm['map_settings[renameConfirmed]']->tick();
        $client->submit($editForm);
        self::assertResponseStatusCodeSame(303);
        $client->request('GET', '/renamed');
        self::assertResponseIsSuccessful();

        $this->assertSame([], $this->readEntriesKeptByTheBuilder($builder));

        $crawler = $client->request('GET', '/admin/maps/renamed/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());
        self::assertResponseRedirects('/admin');
        $client->request('GET', '/renamed');
        self::assertResponseStatusCodeSame(404);

        $this->assertSame([], $this->readEntriesKeptByTheBuilder($builder));
    }

    /**
     * Every array the builder holds between two requests, whatever the name of its property.
     *
     * @return array<int|string, mixed>
     */
    private function readEntriesKeptByTheBuilder(MapConfigBuilder $builder): array
    {
        $entriesKeptByTheBuilder = [];
        foreach ((new ReflectionObject($builder))->getProperties() as $property) {
            $propertyValue = $property->getValue($builder);
            if (is_array($propertyValue)) {
                $entriesKeptByTheBuilder += $propertyValue;
            }
        }

        return $entriesKeptByTheBuilder;
    }
}
