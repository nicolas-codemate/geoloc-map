<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\DatabaseMapConfigurationSource;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Tests\Support\ErrorSummaryAssertionsTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationTimeRulesFormTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use ErrorSummaryAssertionsTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SAVE_BUTTON_LABEL = 'Enregistrer les règles horaires';

    private const string FIXTURE_PATH = __DIR__ . '/../Fixtures/geoloc_test.json';

    private const array EVERY_HOLIDAY_KEYWORD = [
        'new_year', 'easter_monday', 'labor_day', 'victory_day', 'ascension', 'whit_monday',
        'bastille_day', 'assumption', 'all_saints', 'armistice', 'christmas',
    ];

    private const array MAP_WITH_A_SANDBOX_OBJECT = [
        'mapName' => 'fleet',
        'objects' => [
            ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng', 'enable_sandbox' => true],
        ],
    ];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testPageShowsTheStoredRulesInOrderWithTheirSummary(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['christmas'], 'startTime' => 'closed'],
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']]],
                ],
            ],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertSame('Règles horaires de la carte « fleet » — geoloc-map', $crawler->filter('title')->text());
        $this->assertSame('fleet', $crawler->filter('h1')->text());
        $rules = $crawler->filter('ol[data-time-rule-list] > li[data-time-rule]');
        $this->assertCount(2, $rules);
        $this->assertSame('Priorité 1', $rules->eq(0)->filter('legend')->first()->text());
        $this->assertSame('Noël : fermé', $rules->eq(0)->filter('[data-time-rule-summary]')->text());
        $this->assertTrue($rules->eq(0)->filter('[data-time-rule-editor]')->getNode(0)->hasAttribute('hidden'));
        $this->assertSame('false', $rules->eq(0)->filter('[data-time-rule-action="toggle-editor"]')->attr('aria-expanded'));
        $this->assertSame('Priorité 2', $rules->eq(1)->filter('legend')->first()->text());
        $this->assertSame('Du lundi au vendredi : 8h à 12h et 14h à 18h', $rules->eq(1)->filter('[data-time-rule-summary]')->text());
        $this->assertStringContainsString('Fuseau horaire :', $crawler->filter('main')->text());
        $this->assertStringContainsString('Un créneau ne peut pas passer minuit', $rules->eq(1)->filter('[data-time-slots-section]')->text());
        $this->assertTrue($crawler->filter('[data-empty-time-rules]')->getNode(0)->hasAttribute('hidden'));
    }

    public function testPageDisablesMovingTheFirstRuleUpAndTheLastRuleDown(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['christmas'], 'startTime' => 'closed'],
                    ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '12:00'],
                    ['days' => ['Tuesday'], 'startTime' => '08:00', 'endTime' => '12:00'],
                ],
            ],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $moveButtonStates = $crawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->each(static fn (Crawler $rule): array => [
            'move-up' => null === $rule->filter('[data-time-rule-action="move-up"]')->attr('disabled') ? 'enabled' : 'disabled',
            'move-down' => null === $rule->filter('[data-time-rule-action="move-down"]')->attr('disabled') ? 'enabled' : 'disabled',
        ]);
        $this->assertSame([
            ['move-up' => 'disabled', 'move-down' => 'enabled'],
            ['move-up' => 'enabled', 'move-down' => 'enabled'],
            ['move-up' => 'enabled', 'move-down' => 'disabled'],
        ], $moveButtonStates);
    }

    public function testMapWithoutRuleShowsThatItIsAlwaysOpen(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertSame('Aucune règle : la carte est toujours ouverte', $crawler->filter('[data-empty-time-rules]')->text());
        $this->assertFalse($crawler->filter('[data-empty-time-rules]')->getNode(0)->hasAttribute('hidden'));
        $this->assertCount(0, $crawler->filter('ol[data-time-rule-list] > li'));
    }

    public function testPageShowsTheCurrentStateTheDecidingRuleAndTheNextChange(): void
    {
        static::mockTime(new DateTimeImmutable('2025-06-13 17:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['french_holidays'], 'startTime' => 'closed'],
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                ],
            ],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertSame(
            "Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 8h à 18h). Prochaine fermeture : aujourd'hui après 18h.",
            $crawler->filter('[data-schedule-state]')->text(),
        );
    }

    public function testScheduleStateIsHiddenLikeTheOtherSavedRulesFeedbackOnceTheRulesAreEdited(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->assertCount(1, $crawler->filter('[data-schedule-state][data-saved-rules-feedback]'));
    }

    public function testSuccessFlashCarriesTheMarkerThatHidesItAtTheFirstChange(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [['weekdays' => ['Monday'], 'mode' => 'open_all_day']]);
        $reopenedCrawler = $client->followRedirect();

        $this->assertCount(1, $reopenedCrawler->filter('.flash-message[data-flash-type="success"][role="status"][data-controller="flash-message"]'));
    }

    public function testPageHoldsTheTemplateOfTheLineThatReplacesADeletedRule(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $placeholderTemplate = $crawler->filter('template[data-removed-time-rule-prototype]');
        $this->assertCount(1, $placeholderTemplate);

        $placeholderCrawler = new Crawler($placeholderTemplate->html());
        $this->assertCount(1, $placeholderCrawler->filter('[data-removed-time-rule]'));
        $this->assertSame('Règle supprimée', $placeholderCrawler->filter('[data-removed-time-rule] > span')->text());
        $restoreButton = $placeholderCrawler->filter('button[data-time-rule-action="restore-rule"][type="button"]');
        $this->assertCount(1, $restoreButton);
        $this->assertStringStartsWith('Rétablir', $restoreButton->text());
    }

    public function testPageHoldsAnEmptyHiddenSummaryInTheTemplateOfANewRuleAndShowsTheSummaryOfASavedRule(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['christmas'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $ruleTemplate = new Crawler($crawler->filter('template[data-time-rule-prototype]')->html());
        $newRuleSummary = $ruleTemplate->filter('[data-time-rule-summary]');
        $this->assertCount(1, $newRuleSummary);
        $this->assertSame('', $newRuleSummary->text());
        $this->assertTrue($newRuleSummary->getNode(0)->hasAttribute('hidden'));
        $this->assertFalse($ruleTemplate->filter('[data-time-rule-untitled]')->getNode(0)->hasAttribute('hidden'));

        $savedRuleSummary = $crawler->filter('ol[data-time-rule-list] > li[data-time-rule] [data-time-rule-summary]');
        $this->assertCount(1, $savedRuleSummary);
        $this->assertFalse($savedRuleSummary->getNode(0)->hasAttribute('hidden'));
    }

    public function testPageOfAMapWithoutRuleShowsThatNothingWillChange(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertSame(
            "Actuellement ouverte, la carte n'a aucune règle. Aucun changement prévu.",
            $crawler->filter('[data-schedule-state]')->text(),
        );
    }

    public function testARefusedSubmissionShowsNoScheduleState(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [['mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertCount(0, $submittedCrawler->filter('[data-schedule-state]'));
    }

    private const array HOLIDAYS_CLOSED_AFTER_WEEKDAYS = [
        'mapName' => 'fleet',
        'time_ranges' => [
            ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
        ],
    ];

    public function testPageShowsTheWeekAndTheNextExceptionsOfTheRules(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertCount(7, $dayLines);
        $this->assertSame("lundi 22/12 : 8h à 18h", $dayLines[0]);
        $this->assertSame("jeudi 25/12 (Noël, règle 1) : 8h à 18h", $dayLines[3]);
        $this->assertSame("samedi 27/12 : fermé", $dayLines[5]);
        $exceptionLines = $crawler->filter('[data-particular-days] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertLessThanOrEqual(10, count($exceptionLines));
        $this->assertSame("jeu. 25/12, Noël : 8h à 18h (règle 1)", $exceptionLines[0]);
        $this->assertSame("jeu. 01/01, Jour de l'an : 8h à 18h (règle 1)", $exceptionLines[1]);
        $this->assertCount(7, $crawler->filter('.upcoming-day'));
        $this->assertSame("Fuseau horaire : Europe/Paris.", $crawler->filter('[data-upcoming-days] > p')->first()->text());
    }

    public function testTheRulesAreBuiltOncePerDisplayAndARuleThatCannotBeReadKeepsTheNumberOfTheNextRule(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['not_a_day'], 'startTime' => 'closed'],
                    ['days' => ['christmas', 'Monday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                ],
            ],
        ], keepKernelBetweenRequests: true);
        $logger = static::getContainer()->get('logger');
        $this->assertInstanceOf(Logger::class, $logger);
        $warningHandler = new TestHandler(Level::Warning);
        $logger->pushHandler($warningHandler);
        // A warning is written once per process, so it does not tell how many times the rules are built.
        $mapConfigBuilder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource([]), logger: $logger);
        $countedMapConfigBuilder = $this->createMock(MapConfigBuilder::class);
        $countedMapConfigBuilder->expects($this->once())
            ->method('buildTimeRuleContainer')
            ->willReturnCallback($mapConfigBuilder->buildTimeRuleContainer(...));
        static::getContainer()->set(MapConfigBuilder::class, $countedMapConfigBuilder);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $ignoredRuleWarnings = array_filter(
            $warningHandler->getRecords(),
            static fn (LogRecord $logRecord): bool => str_ends_with($logRecord->message, 'La règle est ignorée.'),
        );
        $this->assertCount(1, $ignoredRuleWarnings);
        $this->assertStringContainsString('règle n° 2', $crawler->filter('[data-schedule-state]')->text());
        $this->assertSame("jeudi 25/12 (Noël, règle 2) : 8h à 18h", $crawler->filter('[data-upcoming-days-text] li')->eq(3)->text());
        $this->assertSame("jeu. 25/12, Noël : 8h à 18h (règle 2)", $crawler->filter('[data-particular-days] li')->first()->text());
    }

    public function testExceptionLinesAreCappedAtTenAndTheHolidaysClosedFirstReadClosed(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['french_holidays'], 'startTime' => 'closed'],
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                ],
            ],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $exceptionLines = $crawler->filter('[data-particular-days] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertCount(10, $exceptionLines);
        $this->assertSame("jeu. 25/12, Noël : fermé (règle 1)", $exceptionLines[0]);
    }

    public function testMapWithoutRuleShowsEveryDayOpenAndNoExceptions(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertCount(7, $dayLines);
        foreach ($dayLines as $dayLine) {
            $this->assertStringEndsWith(" : ouvert toute la journée", $dayLine);
        }
        $this->assertCount(0, $crawler->filter('[data-particular-days]'));
    }

    public function testMapWithoutRuleShowsAWeekEndingOnAClockChangeDayWholeAndOpen(): void
    {
        static::mockTime(new DateTimeImmutable('2026-10-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertCount(7, $dayLines);
        $this->assertSame("dimanche 25/10\u{202F}: ouvert toute la journée", $dayLines[6]);
    }

    public function testTheGridStartsOnTheMondayOfTheCurrentWeekDuringTheWeek(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-24 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertCount(7, $dayLines);
        $this->assertSame("lundi 22/12\u{202F}: 8h à 18h", $dayLines[0]);
        $this->assertSame("dimanche 28/12\u{202F}: fermé", $dayLines[6]);
        $this->assertSame('Semaine du lundi 22/12', $crawler->filter('#upcoming-days-title')->text());
    }

    public function testTheGridShowsTheNextWeekOnSunday(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-28 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertCount(7, $dayLines);
        $this->assertSame("lundi 29/12\u{202F}: 8h à 18h", $dayLines[0]);
        $this->assertSame("dimanche 04/01\u{202F}: fermé", $dayLines[6]);
        $this->assertSame('Semaine du lundi 29/12', $crawler->filter('#upcoming-days-title')->text());
    }

    public function testTheWeekInTheAddressIsShownWithLinksToTheNeighbourWeeksAndBackToTheCurrentWeek(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet') . '?week=2025-12-31');

        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertSame("lundi 29/12\u{202F}: 8h à 18h", $dayLines[0]);
        $this->assertSame("jeudi 01/01 (Jour de l'an, règle 1)\u{202F}: 8h à 18h", $dayLines[3]);
        $this->assertSame('Semaine du lundi 29/12', $crawler->filter('#upcoming-days-title')->text());
        $this->assertSame('/admin/maps/fleet/time-rules?week=2025-12-22', $crawler->selectLink('‹ Semaine précédente')->attr('href'));
        $this->assertSame('/admin/maps/fleet/time-rules?week=2026-01-05', $crawler->selectLink('Semaine suivante ›')->attr('href'));
        $this->assertSame('/admin/maps/fleet/time-rules', $crawler->selectLink('Cette semaine')->attr('href'));
        $this->assertSame('2025-12-29', $crawler->filter('#week-picker-day')->attr('value'));
        $exceptionLines = $crawler->filter('[data-particular-days] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertSame("jeu. 25/12, Noël\u{202F}: 8h à 18h (règle 1)", $exceptionLines[0]);
    }

    public function testTheCurrentWeekOffersNoLinkBackToItself(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->assertCount(0, $crawler->selectLink('Cette semaine'));
        $this->assertCount(1, $crawler->selectLink('‹ Semaine précédente'));
        $this->assertSame('2024-12-23', $crawler->filter('#week-picker-day')->attr('min'));
        $this->assertSame('2026-12-27', $crawler->filter('#week-picker-day')->attr('max'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableWeekProvider(): iterable
    {
        yield 'not a date' => ['abc'];
        yield 'a day that does not exist' => ['2025-02-30'];
        yield 'a date with a time' => ['2025-12-31 10:00'];
        yield 'one week after the last showable week' => ['2026-12-28'];
        yield 'one week before the first showable week' => ['2024-12-22'];
    }

    #[DataProvider('unusableWeekProvider')]
    public function testAnUnusableWeekInTheAddressShowsTheCurrentWeek(string $requestedWeek): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet') . '?week=' . rawurlencode($requestedWeek));

        self::assertResponseIsSuccessful();
        $this->assertSame('Semaine du lundi 22/12', $crawler->filter('#upcoming-days-title')->text());
        $this->assertCount(0, $crawler->selectLink('Cette semaine'));
    }

    public function testTheLastShowableWeekOffersNoNextWeek(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet') . '?week=2026-12-27');

        $this->assertSame('Semaine du lundi 21/12', $crawler->filter('#upcoming-days-title')->text());
        $this->assertCount(0, $crawler->selectLink('Semaine suivante ›'));
        $this->assertCount(1, $crawler->selectLink('‹ Semaine précédente'));
    }

    public function testAChosenWeekContainingTheSpringClockChangeKeepsItsSlots(): void
    {
        static::mockTime(new DateTimeImmutable('2026-03-10 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'startTime' => '01:00', 'endTime' => '18:00']]],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet') . '?week=2026-03-29');

        $dayLines = $crawler->filter('[data-upcoming-days-text] li')->each(static fn (Crawler $line): string => $line->text());
        $this->assertSame("lundi 23/03\u{202F}: 1h à 18h", $dayLines[0]);
        $this->assertSame("dimanche 29/03\u{202F}: 1h à 18h", $dayLines[6]);
    }

    public function testRulesOnWeekdaysOnlyShowNoExceptions(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday', 'Tuesday'], 'startTime' => '08:00', 'endTime' => '18:00']]],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->assertCount(1, $crawler->filter('[data-upcoming-days]'));
        $this->assertCount(0, $crawler->filter('[data-particular-days]'));
    }

    public function testTheGridAndTheExceptionsAreHiddenOnceTheRulesAreEditedAndTheGridIsHiddenFromScreenReaders(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->assertCount(1, $crawler->filter('[data-upcoming-days][data-saved-rules-feedback]'));
        $this->assertCount(1, $crawler->filter('[data-particular-days][data-saved-rules-feedback]'));
        $this->assertSame('true', $crawler->filter('[data-upcoming-days] .upcoming-days-grid')->attr('aria-hidden'));
    }

    public function testARefusedSubmissionShowsNeitherTheGridNorTheExceptions(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [['mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertCount(0, $submittedCrawler->filter('[data-upcoming-days]'));
        $this->assertCount(0, $submittedCrawler->filter('[data-particular-days]'));
    }

    public function testAnActiveManualClosureIsAnnouncedAboveTheGridThatKeepsShowingTheRules(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);
        $client->request('GET', '/admin/maps/fleet/close');
        $client->submitForm('Fermer la carte', ['reopensOnDate' => '', 'reopensAtTime' => '15h']);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->assertSame(
            "La carte est fermée manuellement jusqu'à 15h aujourd'hui. La grille montre ses règles horaires, qui s'appliquent de nouveau à la réouverture.",
            $crawler->filter('[data-upcoming-days-closure]')->text(),
        );
        $this->assertSame("lundi 22/12 : 8h à 18h", $crawler->filter('[data-upcoming-days-text] li')->first()->text());
    }

    public function testNoClosureLineIsShownWhenTheMapIsNotClosedManually(): void
    {
        static::mockTime(new DateTimeImmutable('2025-12-22 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::HOLIDAYS_CLOSED_AFTER_WEEKDAYS]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->assertCount(0, $crawler->filter('[data-upcoming-days-closure]'));
    }

    public function testPageOffersToDiscardTheChangesOnlyOnceThereAreSome(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        self::assertResponseIsSuccessful();
        $discardLink = $crawler->filter('.save-bar a[data-discard-changes]');
        $this->assertCount(1, $discardLink);
        $this->assertSame('Annuler les modifications', $discardLink->text());
        $this->assertSame($this->timeRulesUrl('fleet'), $discardLink->attr('href'));
        $this->assertTrue($discardLink->getNode(0)->hasAttribute('hidden'));
    }

    public function testARefusedSubmissionShowsTheDiscardLinkBecauseTheChangesAreNotSaved(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [['mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertFalse($submittedCrawler->filter('.save-bar a[data-discard-changes]')->getNode(0)->hasAttribute('hidden'));
    }

    public function testSavingRulesInANewOrderStoresThemInThatOrder(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00']]],
                    ['days' => ['christmas'], 'startTime' => 'closed'],
                ],
            ],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $submittedRules = $this->readSubmittedRules($crawler);
        $this->submitRules($client, $crawler, [$submittedRules[1], $submittedRules[0]]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame($this->timeRulesUrl('fleet'), $client->getResponse()->headers->get('Location'));
        $this->assertSame(
            [['days' => ['christmas'], 'startTime' => 'closed'], ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '12:00']],
            $this->fetchStoredTimeRules('fleet'),
        );
        $this->assertSame([0, 1], $this->fetchStoredPositions());

        $reopenedCrawler = $client->followRedirect();
        $this->assertStringContainsString('Les règles horaires de la carte « fleet » ont été enregistrées.', $reopenedCrawler->filter('[role="status"]')->text());
        $reopenedRules = $reopenedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]');
        $this->assertSame('Noël : fermé', $reopenedRules->eq(0)->filter('[data-time-rule-summary]')->text());
        $this->assertSame('Lundi : 8h à 12h', $reopenedRules->eq(1)->filter('[data-time-rule-summary]')->text());
    }

    public function testEveryKindOfDayAndEveryModeIsSavedAndShownAgain(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [
            [
                'weekdays' => ['Wednesday'],
                'allFrenchHolidays' => '1',
                'holidays' => ['easter_monday'],
                'dates' => '24/12/2025, 29/02',
                'mode' => 'time_slots',
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
            ],
            ['weekdays' => ['Sunday'], 'mode' => 'open_all_day'],
            ['weekdays' => ['Saturday'], 'mode' => 'closed_all_day'],
        ]);

        self::assertResponseStatusCodeSame(303);
        $expectedTimeRules = [
            [
                'days' => ['Wednesday', 'french_holidays', '02-29', '2025-12-24'],
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
            ],
            ['days' => ['Sunday'], 'startTime' => 'open'],
            ['days' => ['Saturday'], 'startTime' => 'closed'],
        ];
        $this->assertSame($expectedTimeRules, $this->fetchStoredTimeRules('fleet'));

        $reopenedCrawler = $client->followRedirect();
        $this->assertSame(
            [
                [
                    'mode' => 'time_slots',
                    'weekdays' => ['Wednesday'],
                    'allFrenchHolidays' => '1',
                    'holidays' => self::EVERY_HOLIDAY_KEYWORD,
                    'dates' => '29/02, 24/12/2025',
                    'timeSlots' => [['startTime' => '8h', 'endTime' => '12h'], ['startTime' => '14h', 'endTime' => '18h']],
                ],
                ['mode' => 'open_all_day', 'weekdays' => ['Sunday']],
                ['mode' => 'closed_all_day', 'weekdays' => ['Saturday']],
            ],
            $this->normalizeSubmittedRules($this->readSubmittedRules($reopenedCrawler)),
        );
    }

    public function testTheElevenHolidaysSubmittedWithoutTheAllCheckboxAreSavedAsAllHolidaysAndTenAreSavedOneByOne(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $everyHolidayButChristmas = array_values(array_diff(self::EVERY_HOLIDAY_KEYWORD, ['christmas']));

        $this->submitRules($client, $crawler, [
            ['holidays' => self::EVERY_HOLIDAY_KEYWORD, 'mode' => 'closed_all_day'],
            ['holidays' => $everyHolidayButChristmas, 'mode' => 'open_all_day'],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(
            [
                ['days' => ['french_holidays'], 'startTime' => 'closed'],
                ['days' => $everyHolidayButChristmas, 'startTime' => 'open'],
            ],
            $this->fetchStoredTimeRules('fleet'),
        );
    }

    public function testStoredHolidaysAreShownWithTheAllCheckboxCheckedOnlyWhenEveryHolidayIsChecked(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['french_holidays'], 'startTime' => 'closed'],
                    ['days' => self::EVERY_HOLIDAY_KEYWORD, 'startTime' => 'open'],
                    ['days' => ['christmas', 'labor_day'], 'startTime' => 'closed'],
                ],
            ],
        ]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $rules = $crawler->filter('ol[data-time-rule-list] > li[data-time-rule]');
        $this->assertSame([true, 11], $this->readHolidayCheckboxStates($rules->eq(0)));
        $this->assertSame([true, 11], $this->readHolidayCheckboxStates($rules->eq(1)));
        $this->assertSame([false, 2], $this->readHolidayCheckboxStates($rules->eq(2)));
        $this->assertSame('Jours fériés : ouvert toute la journée', $rules->eq(1)->filter('[data-time-rule-summary]')->text());
        $this->assertSame('Fête du Travail et Noël : fermé', $rules->eq(2)->filter('[data-time-rule-summary]')->text());
    }

    public function testEachRuleAndTheNewRuleTemplateAskForTheModeBeforeTheDaysAndOfferTheWeekdayShortcuts(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => 'open']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $savedRule = $crawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->eq(0);
        $newRuleTemplate = new Crawler($crawler->filter('template[data-time-rule-prototype]')->html());

        foreach ([$savedRule, $newRuleTemplate->filter('[data-time-rule]')] as $rule) {
            $editorLegends = $rule->filter('[data-time-rule-editor] legend')->each(static fn (Crawler $legend): string => trim($legend->text()));
            $this->assertSame(['Mode', 'Jours'], array_slice($editorLegends, 0, 2));
            $this->assertContains('Jours fériés précis', $editorLegends);
            $this->assertSame(
                ['Du lundi au vendredi', 'Week-end', 'Tous les jours'],
                $rule->filter('button[data-time-rule-action="apply-weekday-shortcut"]')->each(static fn (Crawler $button): string => $button->text()),
            );
            $this->assertSame(
                ['false', 'false', 'false'],
                $rule->filter('button[data-time-rule-action="apply-weekday-shortcut"]')->each(static fn (Crawler $button): string => $button->attr('aria-pressed') ?? ''),
            );
        }
    }

    public function testWeekdayShortcutsCarryTheDaysTheyApply(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $newRuleTemplate = new Crawler($crawler->filter('template[data-time-rule-prototype]')->html());

        $this->assertSame(
            ['Monday,Tuesday,Wednesday,Thursday,Friday', 'Saturday,Sunday', 'Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday'],
            $newRuleTemplate->filter('button[data-time-rule-action="apply-weekday-shortcut"]')->each(static fn (Crawler $button): string => $button->attr('data-weekday-shortcut-days') ?? ''),
        );
    }

    public function testThePanelExplainsThatTheDayChoosesTheRuleThenTheTimeDecidesInThatRuleOnly(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $panel = $crawler->filter('aside.time-rules-explanation');
        $this->assertSame("La carte décide en deux temps\u{202F}:", $panel->filter('p')->eq(0)->text());
        $steps = $panel->filter('ol > li')->each(static fn (Crawler $step): string => $step->text());
        $this->assertSame(
            [
                "Le jour choisit la règle. Les règles sont lues une par une, dans l'ordre, et la lecture s'arrête à la première règle qui contient le jour actuel.",
                "L'heure décide, dans cette règle seulement. La carte est ouverte pendant ses créneaux et fermée en dehors, même si une règle plus bas l'ouvrirait.",
            ],
            $steps,
        );
        $this->assertStringContainsString('Sans aucune règle, la carte est toujours ouverte. Si aucune règle ne contient le jour actuel, elle est fermée.', $panel->text());
    }

    public function testTheErrorSummaryListsTheModeBeforeTheDatesOfARule(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [['weekdays' => ['Monday'], 'dates' => 'abc']]);

        self::assertResponseStatusCodeSame(422);
        $messages = $submittedCrawler->filter('[data-form-error-summary] a')->each(static fn (Crawler $link): string => $link->text());
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('Choisissez un mode.', $messages[0]);
        $this->assertStringContainsString('Saisissez des dates comme 24/12', $messages[1]);
    }

    public function testFrenchDatesAreStoredInThePivotFormatAndStoredDatesAreShownInFrench(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [
            ['dates' => '24/12/2026, 25/12, 1/5', 'mode' => 'open_all_day'],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(
            [['days' => ['05-01', '12-25', '2026-12-24'], 'startTime' => 'open']],
            $this->fetchStoredTimeRules('fleet'),
        );

        $reopenedCrawler = $client->followRedirect();
        $reopenedRule = $reopenedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->first();
        $this->assertSame('01/05, 25/12, 24/12/2026', $reopenedRule->filter('input[name$="[dates]"]')->attr('value'));
    }

    public function testAnnualAndPreciseDatesOfOneFieldAreSavedAnnualFirstThenChronologicalAndShownInThatOrder(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [['dates' => '24/12/2025, 24/12, 01/05', 'mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([['days' => ['05-01', '12-24', '2025-12-24'], 'startTime' => 'open']], $this->fetchStoredTimeRules('fleet'));

        $reopenedCrawler = $client->followRedirect();
        $reopenedRule = $reopenedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->first();
        $this->assertSame('01/05, 24/12, 24/12/2025', $reopenedRule->filter('input[name$="[dates]"]')->attr('value'));
        $this->assertSame("01/05, 24/12 et 24/12/2025\u{202F}: ouvert toute la journée", $reopenedRule->filter('[data-time-rule-summary]')->text());
    }

    public function testEachRuleOffersOneDatesFieldAndAHiddenTagsAreaWhoseEntryFieldIsNotSubmitted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['05-01'], 'startTime' => 'open']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $savedRule = $crawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->eq(0);
        $newRuleTemplate = (new Crawler($crawler->filter('template[data-time-rule-prototype]')->html()))->filter('[data-time-rule]');

        foreach ([$savedRule, $newRuleTemplate] as $rule) {
            $this->assertCount(1, $rule->filter('input[name$="[dates]"]'));
            $this->assertCount(0, $rule->filter('input[name$="[annualDates]"], input[name$="[fullDates]"]'));
            $this->assertSame('Dates', trim($rule->filter('[data-date-list-field] label')->text()));
            $this->assertSame('Sans année, la date revient chaque année.', trim($rule->filter('[data-date-list-field] [id$="_dates_help"]')->text()));

            $tagsArea = $rule->filter('fieldset[data-date-tags-area]');
            $this->assertCount(1, $tagsArea);
            $this->assertNotNull($tagsArea->getNode(0)->attributes->getNamedItem('hidden'));
            $entryInput = $tagsArea->filter('input[data-date-entry-input]');
            $this->assertNull($entryInput->attr('name'));
            $this->assertSame($entryInput->attr('id'), $tagsArea->filter('label')->last()->attr('for'));
        }

        $this->assertSame('01/05', $savedRule->filter('input[name$="[dates]"]')->attr('value'));
    }

    public function testLenientTimesAreStoredAsHoursAndMinutesAndShownAgainAsHoursAndMinutes(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [
            [
                'weekdays' => ['Monday'],
                'mode' => 'time_slots',
                'timeSlots' => [['startTime' => '8h', 'endTime' => '12h'], ['startTime' => '13:30', 'endTime' => '1800']],
            ],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(
            [['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '13:30', 'endTime' => '18:00']]]],
            $this->fetchStoredTimeRules('fleet'),
        );

        $reopenedCrawler = $client->followRedirect();
        $this->assertSame(
            [['mode' => 'time_slots', 'weekdays' => ['Monday'], 'timeSlots' => [['startTime' => '8h', 'endTime' => '12h'], ['startTime' => '13h30', 'endTime' => '18h']]]],
            $this->normalizeSubmittedRules($this->readSubmittedRules($reopenedCrawler)),
        );
    }

    public function testTimeFieldsDoNotCutATimeWrittenWithSpacesSoItKeepsItsMinutes(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '12:00']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $timeFieldsWithAMaximumLength = $crawler->filter('input[name$="[startTime]"][maxlength], input[name$="[endTime]"][maxlength]');
        $this->assertCount(0, $timeFieldsWithAMaximumLength);

        $this->submitRules($client, $crawler, [
            ['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [['startTime' => '08 h 30', 'endTime' => '18 : 30']]],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(
            [['days' => ['Monday'], 'startTime' => '08:30', 'endTime' => '18:30']],
            $this->fetchStoredTimeRules('fleet'),
        );
    }

    public function testEveryDateThatDoesNotExistIsReportedOnceAndTheRuleIsNotAskedForADay(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [
            ['dates' => '30/02, 31/04, 29/02/2025, 31/04/2026', 'mode' => 'open_all_day'],
        ]);

        self::assertResponseStatusCodeSame(422);
        $ruleOnPage = $submittedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->first();
        $this->assertSame(
            [
                "La date annuelle «\u{202F}30/02\u{202F}» n'existe pas.",
                "La date annuelle «\u{202F}31/04\u{202F}» n'existe pas.",
                "La date «\u{202F}29/02/2025\u{202F}» n'existe pas.",
                "La date «\u{202F}31/04/2026\u{202F}» n'existe pas.",
            ],
            $ruleOnPage->filter('[id*="_error"]')->each(static fn (Crawler $error): string => $error->text()),
        );
        $this->assertCount(4, $submittedCrawler->filter('[data-form-error-summary] a'));
        $this->assertSame([['days' => ['Monday'], 'startTime' => 'closed']], $this->fetchStoredTimeRules('fleet'));
    }

    public function testDatesSeparatedByUnicodeSpacesAreSavedLikeTheSummaryOfThePageReadsThem(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [
            ['dates' => "01/05,\u{00A0}24/12,\u{00A0}24/12/2026\u{202F}, 25/12/2026", 'mode' => 'closed_all_day'],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(
            [['days' => ['05-01', '12-24', '2026-12-24', '2026-12-25'], 'startTime' => 'closed']],
            $this->fetchStoredTimeRules('fleet'),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedRulesProvider(): iterable
    {
        $slot = static fn (string $startTime, string $endTime): array => ['startTime' => $startTime, 'endTime' => $endTime];

        yield 'no day' => [['mode' => 'open_all_day'], 'Choisissez au moins un jour pour cette règle.'];
        yield 'time slots mode without slot' => [['weekdays' => ['Monday'], 'mode' => 'time_slots'], 'Ajoutez au moins un créneau horaire.'];
        yield 'slot without end' => [['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [$slot('08:00', '')]], "Chaque créneau a besoin d'un début et d'une fin."];
        yield 'time 24:00' => [['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [$slot('08:00', '24:00')]], "L'heure « 24:00 » n'est pas lisible : saisissez une heure de 0h à 23h59, comme 8h ou 8h30."];
        yield 'time 8h60 is quoted as typed' => [['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [$slot('8h60', '12h')]], "L'heure « 8h60 » n'est pas lisible : saisissez une heure de 0h à 23h59, comme 8h ou 8h30."];
        yield 'start equals end' => [['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [$slot('08:00', '08:00')]], 'Le créneau de 8h à 8h doit finir après son début.'];
        yield 'slot crossing midnight' => [['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [$slot('22:00', '06:00')]], 'Le créneau de 22h à 6h passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22h à 23h59 et de 0h à 6h.'];
        yield 'overlapping slots' => [['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [$slot('08:00', '12:00'), $slot('12:00', '18:00')]], 'Les créneaux de 8h à 12h et de 12h à 18h se chevauchent'];
        yield 'annual date that does not exist' => [['dates' => '30/02', 'mode' => 'open_all_day'], "La date annuelle «\u{202F}30/02\u{202F}» n'existe pas."];
        yield 'precise date that does not exist' => [['dates' => '29/02/2025', 'mode' => 'open_all_day'], "La date «\u{202F}29/02/2025\u{202F}» n'existe pas."];
        yield 'date with a wrong format' => [['weekdays' => ['Monday'], 'dates' => 'abc', 'mode' => 'open_all_day'], 'Saisissez des dates comme 24/12 ou 24/12/2025, séparées par des virgules.'];
        yield 'annual date in the old month-first order' => [['weekdays' => ['Monday'], 'dates' => '05-01', 'mode' => 'open_all_day'], 'Saisissez des dates comme 24/12 ou 24/12/2025, séparées par des virgules.'];
        yield 'precise date in the old year-first order' => [['weekdays' => ['Monday'], 'dates' => '2025-12-24', 'mode' => 'open_all_day'], 'Saisissez des dates comme 24/12 ou 24/12/2025, séparées par des virgules.'];
    }

    /**
     * @param array<string, mixed> $refusedRule
     */
    #[DataProvider('refusedRulesProvider')]
    public function testARefusedRuleAnswers422WithItsMessageAndStoresNothing(array $refusedRule, string $expectedMessage): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [$refusedRule]);

        self::assertResponseStatusCodeSame(422);
        $ruleOnPage = $submittedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]')->first();
        $this->assertStringContainsString($expectedMessage, $ruleOnPage->text());
        $this->assertCount(0, $submittedCrawler->filter('form > ul'));
        $this->assertFalse($submittedCrawler->filter('[data-unsaved-changes]')->getNode(0)->hasAttribute('hidden'));
        $this->assertTrue($submittedCrawler->filter('.save-bar [data-submission-failure]')->getNode(0)->hasAttribute('hidden'));
        $this->assertStringContainsString($expectedMessage, $submittedCrawler->filter('[data-form-error-summary]')->text());
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($submittedCrawler, 'Non enregistré', $submittedCrawler->filter('[data-form-error-summary] a')->count());
        $this->assertSame([['days' => ['Monday'], 'startTime' => 'closed']], $this->fetchStoredTimeRules('fleet'));
    }

    public function testPageCarriesTheTimeRulesVersionAndASaveRaisesIt(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $this->assertSame('1', $crawler->filter('input[type="hidden"][name="time_rules[timeRulesVersion]"]')->attr('value'));

        $this->submitRules($client, $crawler, $this->readSubmittedRules($crawler));
        $reopenedCrawler = $client->followRedirect();

        $this->assertSame('2', $reopenedCrawler->filter('input[type="hidden"][name="time_rules[timeRulesVersion]"]')->attr('value'));
    }

    public function testSavingFromAPageOpenedBeforeAnotherSaveIsRefusedAndStoresNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $firstPageCrawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $stalePageCrawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $this->submitRules($client, $firstPageCrawler, [['weekdays' => ['Sunday'], 'mode' => 'open_all_day']]);
        self::assertResponseStatusCodeSame(303);

        $refusedCrawler = $this->submitRules($client, $stalePageCrawler, [['weekdays' => ['Saturday'], 'mode' => 'closed_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('La carte a été modifiée entre-temps.', $refusedCrawler->filter('form > ul')->text());
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($refusedCrawler, 'Non enregistré', 1);
        $this->assertStringContainsString('La carte a été modifiée entre-temps.', $refusedCrawler->filter('[data-form-error-summary]')->text());
        $this->assertSame([['days' => ['Sunday'], 'startTime' => 'open']], $this->fetchStoredTimeRules('fleet'));
        $this->assertSame([0], $this->fetchStoredPositions());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function forgedTimeRulesVersionProvider(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'negative number' => ['-1'];
        yield 'decimal number' => ['1.5'];
        yield 'empty' => [''];
        yield 'missing' => [null];
    }

    #[DataProvider('forgedTimeRulesVersionProvider')]
    public function testASubmissionWithAForgedTimeRulesVersionIsRefused(?string $forgedTimeRulesVersion): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $form = $crawler->selectButton(self::SAVE_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = [['weekdays' => ['Sunday'], 'mode' => 'open_all_day']];
        unset($phpValues['time_rules']['timeRulesVersion']);
        if (null !== $forgedTimeRulesVersion) {
            $phpValues['time_rules']['timeRulesVersion'] = $forgedTimeRulesVersion;
        }

        $refusedCrawler = $client->request('POST', $form->getUri(), $phpValues);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('La carte a été modifiée entre-temps.', $refusedCrawler->filter('form > ul')->text());
        $this->assertSame([['days' => ['Monday'], 'startTime' => 'closed']], $this->fetchStoredTimeRules('fleet'));
    }

    public function testAnInvalidSubmissionShowsTheRulesInTheSubmittedOrder(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [
            ['weekdays' => ['Sunday'], 'mode' => 'closed_all_day'],
            ['mode' => 'open_all_day'],
        ]);

        self::assertResponseStatusCodeSame(422);
        $rules = $submittedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]');
        $this->assertCount(2, $rules);
        $this->assertStringNotContainsString('Choisissez au moins un jour', $rules->eq(0)->text());
        $this->assertStringContainsString('Choisissez au moins un jour pour cette règle.', $rules->eq(1)->text());
    }

    public function testTwoRulesRefusedForTheSameReasonAreNamedByTheirPriorityInTheErrorSummary(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $submittedCrawler = $this->submitRules($client, $crawler, [
            ['weekdays' => ['Monday'], 'mode' => 'time_slots', 'timeSlots' => [['startTime' => '08:00', 'endTime' => '']]],
            ['mode' => 'open_all_day'],
            ['weekdays' => ['Tuesday'], 'mode' => 'time_slots', 'timeSlots' => [['startTime' => '08:00', 'endTime' => '']]],
            ['mode' => 'closed_all_day'],
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            [
                ['#time_rules_timeRules_0_timeSlots_error1', "Règle de priorité 1 – Créneaux horaires\u{202F}: Chaque créneau a besoin d'un début et d'une fin."],
                ['#time_rules_timeRules_1_error1', 'Règle de priorité 2 – Choisissez au moins un jour pour cette règle.'],
                ['#time_rules_timeRules_2_timeSlots_error1', "Règle de priorité 3 – Créneaux horaires\u{202F}: Chaque créneau a besoin d'un début et d'une fin."],
                ['#time_rules_timeRules_3_error1', 'Règle de priorité 4 – Choisissez au moins un jour pour cette règle.'],
            ],
            $submittedCrawler->filter('[data-form-error-summary] a')->each(
                static fn (Crawler $link): array => [$link->attr('href'), $link->text()],
            ),
        );
    }

    public function testARuleCoveredByThePreviousRulesIsReportedAndStillSaved(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, [
            ['weekdays' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'mode' => 'open_all_day'],
            ['weekdays' => ['Monday'], 'mode' => 'closed_all_day'],
        ]);

        self::assertResponseStatusCodeSame(303);
        $reopenedCrawler = $client->followRedirect();
        $rules = $reopenedCrawler->filter('ol[data-time-rule-list] > li[data-time-rule]');
        $this->assertCount(0, $rules->eq(0)->filter('.warning'));
        $this->assertStringContainsString("Cette règle ne s'appliquera jamais", $rules->eq(1)->filter('.warning')->text());
        $this->assertCount(2, $this->fetchStoredTimeRules('fleet'));
    }

    public function testAnOpenPageSeesTheMapClosedByARuleAtItsNextRefresh(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [...self::MAP_WITH_A_SANDBOX_OBJECT, 'custom_message' => 'Véhicule non disponible'],
        ]);
        $visitorClient = new KernelBrowser($client->getKernel());
        $openPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $this->assertTrue($openPage->call('refreshMap')->component()->hasMarkers);

        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $this->submitRules($client, $crawler, [
            ['weekdays' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'mode' => 'closed_all_day'],
        ]);
        self::assertResponseStatusCodeSame(303);

        $refreshedComponent = $openPage->call('refreshMap')->component();
        $this->assertFalse($refreshedComponent->hasMarkers);
        $this->assertSame('Véhicule non disponible', $refreshedComponent->customMessage);
    }

    public function testTwoSlotsAreSavedShownAgainAndOpenTheMapOutsideTheLunchBreakOnly(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SANDBOX_OBJECT]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $everyDay = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $twoSlots = [['startTime' => '8h', 'endTime' => '12h'], ['startTime' => '14h', 'endTime' => '18h']];

        $this->submitRules($client, $crawler, [['weekdays' => $everyDay, 'mode' => 'time_slots', 'timeSlots' => $twoSlots]]);

        self::assertResponseStatusCodeSame(303);
        $reopenedCrawler = $client->followRedirect();
        $this->assertSame(
            [['mode' => 'time_slots', 'weekdays' => $everyDay, 'timeSlots' => $twoSlots]],
            $this->normalizeSubmittedRules($this->readSubmittedRules($reopenedCrawler)),
        );

        $visitorClient = new KernelBrowser($client->getKernel());
        static::mockTime(new DateTimeImmutable('2025-06-10 13:00:00'));
        $publicPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $this->assertFalse($publicPage->call('refreshMap')->component()->hasMarkers);

        static::mockTime(new DateTimeImmutable('2025-06-10 15:00:00'));
        $this->assertTrue($publicPage->call('refreshMap')->component()->hasMarkers);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtureMapNamesProvider(): iterable
    {
        $fixtureMapConfigurations = json_decode((string) file_get_contents(self::FIXTURE_PATH), true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixtureMapConfigurations as $fixtureMapConfiguration) {
            yield $fixtureMapConfiguration['mapName'] => [$fixtureMapConfiguration['mapName']];
        }
    }

    #[DataProvider('fixtureMapNamesProvider')]
    public function testSavingTheFormUnchangedKeepsTheTimeRulesOfTheFixtureMap(string $mapName): void
    {
        $fixtureMapConfiguration = $this->findFixtureMapConfiguration($mapName);
        $client = $this->createLoggedInAdministrationClientWithMaps([$fixtureMapConfiguration]);
        $crawler = $client->request('GET', $this->timeRulesUrl($mapName));
        self::assertResponseIsSuccessful();

        $this->submitRules($client, $crawler, $this->readSubmittedRules($crawler));

        self::assertResponseStatusCodeSame(303);
        $this->assertSame($fixtureMapConfiguration['time_ranges'] ?? [], $this->fetchStoredTimeRules($mapName));
    }

    public function testSavingNoRuleEmptiesTheMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));

        $this->submitRules($client, $crawler, []);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(0, $this->countRows('time_rule_definition'));
    }

    public function testSavingKeepsTheGeolocatedObjects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'objects' => [['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['api_key' => 'secret']]],
            ],
        ]);
        $this->alterStoredQueryParameters('Truck');
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        self::assertResponseIsSuccessful();

        $this->submitRules($client, $crawler, [['weekdays' => ['Monday'], 'mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));
    }

    public function testUnknownMapAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $client->request('GET', '/admin/maps/999/time-rules');

        self::assertResponseStatusCodeSame(404);
    }

    public function testPageRequiresAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request('GET', '/admin/maps/fleet/time-rules');

        self::assertResponseRedirects('/admin/login');
    }

    public function testSubmissionWithoutCsrfTokenIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
        ]);
        $crawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $phpValues = $crawler->selectButton(self::SAVE_BUTTON_LABEL)->form()->getPhpValues();
        $phpValues['time_rules']['timeRules'] = [['weekdays' => ['Tuesday'], 'mode' => 'open_all_day']];
        unset($phpValues['time_rules']['_token']);

        $client->request('POST', $this->timeRulesUrl('fleet'), $phpValues);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([['days' => ['Monday'], 'startTime' => 'closed']], $this->fetchStoredTimeRules('fleet'));
    }

    public function testListLinksToTheMapAndEachPageOfTheMapLinksToTheOthersThroughItsTabs(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);
        $tabUrls = [
            'Réglages' => '/admin/maps/fleet/edit',
            'Objets géolocalisés' => '/admin/maps/fleet/objects',
            'Règles horaires' => '/admin/maps/fleet/time-rules',
        ];

        $listCrawler = $client->request('GET', '/admin');
        $this->assertSame($tabUrls['Réglages'], $listCrawler->filter('tbody th a.map-list-name')->attr('href'));

        foreach ($tabUrls as $currentTabLabel => $currentTabUrl) {
            $pageCrawler = $client->request('GET', $currentTabUrl);
            self::assertResponseIsSuccessful();

            $tabLinks = $pageCrawler->filter('.map-sheet-tabs a');
            $this->assertSame(array_values($tabUrls), $tabLinks->each(static fn (Crawler $tabLink): ?string => $tabLink->attr('href')));
            $this->assertStringStartsWith($currentTabLabel, $pageCrawler->filter('.map-sheet-tabs a[aria-current="page"]')->text());
        }
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function submitRules(KernelBrowser $client, Crawler $crawler, array $rules): Crawler
    {
        $form = $crawler->selectButton(self::SAVE_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = $rules;

        return $client->request('POST', $form->getUri(), $phpValues);
    }

    /**
     * @return array{bool, int} whether the "all holidays" checkbox is checked, and how many holiday checkboxes are
     */
    private function readHolidayCheckboxStates(Crawler $rule): array
    {
        $isAllChecked = $rule->filter('input[name$="[allFrenchHolidays]"][checked]')->count() > 0;
        $checkedHolidaysCount = $rule->filter('input[name$="[holidays][]"][checked]')->count();

        return [$isAllChecked, $checkedHolidaysCount];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    private function readSubmittedRules(Crawler $crawler): array
    {
        $phpValues = $crawler->selectButton(self::SAVE_BUTTON_LABEL)->form()->getPhpValues();

        return array_filter(
            $phpValues['time_rules']['timeRules'] ?? [],
            static fn (int|string $ruleKey): bool => '__rule__' !== $ruleKey,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param array<int|string, array<string, mixed>> $submittedRules
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeSubmittedRules(array $submittedRules): array
    {
        return array_values(array_map(
            static fn (array $submittedRule): array => array_map(
                static fn (mixed $value): mixed => is_array($value) && !is_array(reset($value)) ? array_values($value) : $value,
                array_filter($submittedRule, static fn (mixed $value): bool => '' !== $value && [] !== $value),
            ),
            $submittedRules,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function findFixtureMapConfiguration(string $mapName): array
    {
        $fixtureMapConfigurations = json_decode((string) file_get_contents(self::FIXTURE_PATH), true, flags: JSON_THROW_ON_ERROR);
        $fixtureMapConfiguration = array_find(
            $fixtureMapConfigurations,
            static fn (array $candidate): bool => $candidate['mapName'] === $mapName,
        );
        $this->assertIsArray($fixtureMapConfiguration);

        return $fixtureMapConfiguration;
    }

    private function timeRulesUrl(string $mapName): string
    {
        return '/admin/maps/' . $mapName . '/time-rules';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchStoredTimeRules(string $mapName): array
    {
        $mapConfiguration = static::getContainer()->get(DatabaseMapConfigurationSource::class)->findByMapName($mapName);
        $this->assertIsArray($mapConfiguration);

        return $mapConfiguration['time_ranges'] ?? [];
    }

    /**
     * @return list<int>
     */
    private function fetchStoredPositions(): array
    {
        $positions = $this->getDatabaseConnection()->fetchFirstColumn('SELECT position FROM time_rule_definition ORDER BY position');

        return array_map(intval(...), $positions);
    }
}
