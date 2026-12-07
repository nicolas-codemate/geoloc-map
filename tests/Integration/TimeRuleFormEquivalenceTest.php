<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\PivotMapConfigurationValidator;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\Validation;

class TimeRuleFormEquivalenceTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'fleet';

    private const array WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    private const array DATES_TO_COMPARE = [
        '2025-04-21' => 'Easter Monday',
        '2025-05-01' => 'Labor Day',
        '2025-05-29' => 'Ascension',
        '2025-07-14' => 'Bastille Day, a Monday',
        '2025-12-24' => 'Christmas Eve, a Wednesday',
        '2025-06-10' => 'a plain Tuesday',
        '2025-06-15' => 'a Sunday',
    ];

    private const array TIMES_TO_COMPARE = ['00:00', '08:00', '09:30', '10:00', '11:59', '12:00', '13:00', '14:00', '17:59', '18:00', '23:59'];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testRulesEnteredInTheFormOpenAndCloseTheMapLikeTheEquivalentJson(): void
    {
        $client = $this->createLoggedInAdministrationClientWithAnEmptyMap();
        $this->submitRulesThroughTheForm($client, [
            ['holidays' => ['easter_monday'], 'mode' => 'open_all_day'],
            ['annualDates' => '05-01', 'mode' => 'time_slots', 'timeSlots' => [['startTime' => '10:00', 'endTime' => '12:00']]],
            ['fullDates' => '2025-12-24', 'mode' => 'time_slots', 'timeSlots' => [['startTime' => '09:00', 'endTime' => '12:00']]],
            ['allFrenchHolidays' => '1', 'mode' => 'closed_all_day'],
            [
                'weekdays' => self::WEEKDAYS,
                'mode' => 'time_slots',
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
            ],
        ]);
        self::assertResponseStatusCodeSame(303);

        $formBuilder = static::getContainer()->get(MapConfigBuilder::class);
        $jsonBuilder = $this->buildJsonMapConfigBuilder([
            ['days' => ['easter_monday'], 'startTime' => 'open'],
            ['days' => ['05-01'], 'timeSlots' => [['startTime' => '10:00', 'endTime' => '12:00']]],
            ['days' => ['2025-12-24'], 'timeSlots' => [['startTime' => '09:00', 'endTime' => '12:00']]],
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
            ['days' => self::WEEKDAYS, 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']]],
        ]);
        $formContainer = $formBuilder->buildMapConfig(self::MAP_NAME)->timeRangeContainer;
        $jsonContainer = $jsonBuilder->buildMapConfig(self::MAP_NAME)->timeRangeContainer;

        $openMomentsCount = 0;
        $closedMomentsCount = 0;
        foreach (self::DATES_TO_COMPARE as $date => $dateDescription) {
            foreach (self::TIMES_TO_COMPARE as $time) {
                $moment = new DatePoint($date . ' ' . $time . ':00');
                $expectedIsOpen = $jsonContainer->matches($moment);

                $this->assertSame($expectedIsOpen, $formContainer->matches($moment), sprintf('%s (%s) at %s', $date, $dateDescription, $time));
                $expectedIsOpen ? ++$openMomentsCount : ++$closedMomentsCount;
            }
        }
        $this->assertGreaterThan(0, $openMomentsCount);
        $this->assertGreaterThan(0, $closedMomentsCount);
    }

    /**
     * @param list<array<string, mixed>> $jsonTimeRanges
     */
    private function buildJsonMapConfigBuilder(array $jsonTimeRanges): MapConfigBuilder
    {
        $jsonMapConfigurationSource = new JsonMapConfigurationSource([
            ['mapName' => self::MAP_NAME, 'time_ranges' => $jsonTimeRanges],
        ]);

        return new MapConfigBuilder($jsonMapConfigurationSource, new MockHttpClient(), new FrenchHolidayCalculator(), new NullLogger(), new PivotMapConfigurationValidator(Validation::createValidator()));
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function submitRulesThroughTheForm(KernelBrowser $client, array $rules): void
    {
        $mapId = $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [self::MAP_NAME]);
        $timeRulesUrl = '/admin/maps/' . $mapId . '/time-rules';

        $crawler = $client->request('GET', $timeRulesUrl);
        $form = $crawler->selectButton('Enregistrer les plages horaires')->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = $rules;

        $client->request('POST', $form->getUri(), $phpValues);
    }

    private function createLoggedInAdministrationClientWithAnEmptyMap(): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $adminPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([['mapName' => self::MAP_NAME]]);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', $adminPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }
}
