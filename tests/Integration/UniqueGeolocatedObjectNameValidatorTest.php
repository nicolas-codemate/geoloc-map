<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Validator\UniqueGeolocatedObjectName;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class UniqueGeolocatedObjectNameValidatorTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string TAKEN_MESSAGE = 'Un objet de cette carte porte déjà ce nom.';

    private ValidatorInterface $validator;

    private int $fleetMapDefinitionId;

    private int $trucksMapDefinitionId;

    private int $truckObjectId;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([
            $this->createPivotMapConfiguration('fleet', ['Truck', 'Van']),
            $this->createPivotMapConfiguration('trucks', ['Bike']),
        ]);

        $container = static::getContainer();
        $this->validator = $container->get(ValidatorInterface::class);
        $mapDefinitionRepository = $container->get(MapDefinitionRepository::class);
        $fleetMapDefinition = $mapDefinitionRepository->findOneBy(['name' => 'fleet']);
        $this->fleetMapDefinitionId = $fleetMapDefinition->getId();
        $this->trucksMapDefinitionId = $mapDefinitionRepository->findOneBy(['name' => 'trucks'])->getId();

        foreach ($mapDefinitionRepository->findGeolocatedObjectSummariesOfMap($fleetMapDefinition) as $summary) {
            if ('Truck' === $summary['name']) {
                $this->truckObjectId = $summary['id'];
            }
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testExistingNameIsRefused(): void
    {
        $this->assertSame(['name' => [self::TAKEN_MESSAGE]], $this->collectUniquenessMessagesByPath('Truck', $this->fleetMapDefinitionId, null));
    }

    public function testExistingNameIsRefusedWhateverItsCase(): void
    {
        $this->assertSame(['name' => [self::TAKEN_MESSAGE]], $this->collectUniquenessMessagesByPath('truck', $this->fleetMapDefinitionId, null));
        $this->assertSame(['name' => [self::TAKEN_MESSAGE]], $this->collectUniquenessMessagesByPath('TRUCK', $this->fleetMapDefinitionId, null));
    }

    public function testNameOfAnotherObjectIsRefusedWhenEditing(): void
    {
        $this->assertSame(['name' => [self::TAKEN_MESSAGE]], $this->collectUniquenessMessagesByPath('van', $this->fleetMapDefinitionId, $this->truckObjectId));
    }

    public function testNameOfTheEditedObjectItselfIsAccepted(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath('Truck', $this->fleetMapDefinitionId, $this->truckObjectId));
        $this->assertSame([], $this->collectUniquenessMessagesByPath('truck', $this->fleetMapDefinitionId, $this->truckObjectId));
    }

    public function testSameNameInAnotherMapIsAccepted(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath('Truck', $this->trucksMapDefinitionId, null));
    }

    public function testFreeNameIsAccepted(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath('Scooter', $this->fleetMapDefinitionId, null));
    }

    public function testBlankNameIsLeftToTheNameRequirements(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath(null, $this->fleetMapDefinitionId, null));
        $this->assertSame([], $this->collectUniquenessMessagesByPath('  ', $this->fleetMapDefinitionId, null));
    }

    public function testNewMapWithoutIdentifierHasNothingToCompareWith(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath('Truck', null, null));
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectUniquenessMessagesByPath(?string $name, ?int $mapDefinitionId, ?int $editedGeolocatedObjectId): array
    {
        $geolocatedObjectSettings = new GeolocatedObjectSettings();
        $geolocatedObjectSettings->mapDefinitionId = $mapDefinitionId;
        $geolocatedObjectSettings->geolocatedObjectId = $editedGeolocatedObjectId;
        $geolocatedObjectSettings->name = $name;

        $messagesByPath = [];
        foreach ($this->validator->validate($geolocatedObjectSettings, new UniqueGeolocatedObjectName()) as $violation) {
            $messagesByPath[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        return $messagesByPath;
    }

    /**
     * @param list<string> $objectNames
     *
     * @return array<string, mixed>
     */
    private function createPivotMapConfiguration(string $mapName, array $objectNames): array
    {
        return [
            'mapName' => $mapName,
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'objects' => array_map(
                static fn (string $objectName): array => ['name' => $objectName, 'enable_sandbox' => true],
                $objectNames,
            ),
        ];
    }
}
