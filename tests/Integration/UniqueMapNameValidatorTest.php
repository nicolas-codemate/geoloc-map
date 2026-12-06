<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Form\Model\MapSettings;
use App\Repository\MapDefinitionRepository;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Validator\UniqueMapName;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class UniqueMapNameValidatorTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private ValidatorInterface $validator;

    private int $fleetMapDefinitionId;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([
            $this->createPivotMapConfiguration('fleet'),
            $this->createPivotMapConfiguration('trucks'),
        ]);

        $container = static::getContainer();
        $this->validator = $container->get(ValidatorInterface::class);
        $fleetMapDefinition = $container->get(MapDefinitionRepository::class)->findOneBy(['name' => 'fleet']);
        $this->fleetMapDefinitionId = $fleetMapDefinition->getId();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testExistingNameIsRefused(): void
    {
        $this->assertSame(['name' => ['Une carte porte déjà ce nom.']], $this->collectUniquenessMessagesByPath('fleet', null));
    }

    public function testExistingNameIsRefusedWhateverItsCase(): void
    {
        $this->assertSame(['name' => ['Une carte porte déjà ce nom.']], $this->collectUniquenessMessagesByPath('FLEET', null));
        $this->assertSame(['name' => ['Une carte porte déjà ce nom.']], $this->collectUniquenessMessagesByPath('Fleet', null));
    }

    public function testNameOfAnotherMapIsRefusedWhenEditing(): void
    {
        $this->assertSame(['name' => ['Une carte porte déjà ce nom.']], $this->collectUniquenessMessagesByPath('trucks', $this->fleetMapDefinitionId));
    }

    public function testNameOfTheEditedMapItselfIsAccepted(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath('fleet', $this->fleetMapDefinitionId));
        $this->assertSame([], $this->collectUniquenessMessagesByPath('FLEET', $this->fleetMapDefinitionId));
    }

    public function testFreeNameIsAccepted(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath('vans', null));
        $this->assertSame([], $this->collectUniquenessMessagesByPath('vans', $this->fleetMapDefinitionId));
    }

    public function testBlankNameIsLeftToTheNameRequirements(): void
    {
        $this->assertSame([], $this->collectUniquenessMessagesByPath(null, null));
        $this->assertSame([], $this->collectUniquenessMessagesByPath('  ', null));
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectUniquenessMessagesByPath(?string $mapName, ?int $editedMapDefinitionId): array
    {
        $mapSettings = new MapSettings();
        $mapSettings->mapDefinitionId = $editedMapDefinitionId;
        $mapSettings->name = $mapName;

        $messagesByPath = [];
        foreach ($this->validator->validate($mapSettings, new UniqueMapName()) as $violation) {
            $messagesByPath[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        return $messagesByPath;
    }

    /**
     * @return array<string, mixed>
     */
    private function createPivotMapConfiguration(string $mapName): array
    {
        return [
            'mapName' => $mapName,
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'objects' => [],
        ];
    }
}
