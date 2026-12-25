<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Service\JsonMapConfigurationSource;
use App\Service\MapPageVersion;
use App\Tests\Support\EarlyHintsRecordingMapController;
use App\Tests\Support\MapConfigBuilderFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Asset\Package;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MapControllerEarlyHintsTest extends TestCase
{
    private const string KNOWN_MAP_NAME = 'known_map';

    public function testKnownMapSendsOnlyTheLeafletStylesheetAsEarlyHints(): void
    {
        $mapController = new EarlyHintsRecordingMapController();

        $this->openMapPage($mapController, self::KNOWN_MAP_NAME);

        $this->assertCount(1, $mapController->linksOfEachEarlyHintsSent);
        $linksOfTheEarlyHints = $mapController->linksOfEachEarlyHintsSent[0];
        $this->assertCount(1, $linksOfTheEarlyHints);
        $this->assertSame('vendor/leaflet/dist/leaflet.min.css', $linksOfTheEarlyHints[0]->getHref());
        $this->assertSame(['preload'], $linksOfTheEarlyHints[0]->getRels());
        $this->assertSame(['as' => 'style'], $linksOfTheEarlyHints[0]->getAttributes());
    }

    public function testUnknownMapSendsNoEarlyHints(): void
    {
        $mapController = new EarlyHintsRecordingMapController();

        try {
            $this->openMapPage($mapController, 'unknown_map');
            $this->fail('An unknown map must answer 404.');
        } catch (NotFoundHttpException) {
        }

        $this->assertSame([], $mapController->linksOfEachEarlyHintsSent);
    }

    private function openMapPage(EarlyHintsRecordingMapController $mapController, string $mapName): void
    {
        $mapConfigurationSource = new JsonMapConfigurationSource([['mapName' => self::KNOWN_MAP_NAME]]);

        $mapController(
            MapConfigBuilderFactory::build($mapConfigurationSource),
            $mapName,
            new NullLogger(),
            new Request(),
            new Packages(new Package(new EmptyVersionStrategy())),
            $mapConfigurationSource,
            new MapPageVersion(new ParameterBag(['container.build_id' => 'a1b2c3d4'])),
        );
    }
}
