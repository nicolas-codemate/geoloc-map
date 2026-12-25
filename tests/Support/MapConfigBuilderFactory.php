<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\FrenchHolidayCalculator;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapConfigurationWarningLogger;
use App\Service\PivotMapConfigurationValidator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MapConfigBuilderFactory
{
    public static function build(
        MapConfigurationSourceInterface $mapConfigurationSource,
        HttpClientInterface $httpClient = new MockHttpClient(),
        LoggerInterface $logger = new NullLogger(),
    ): MapConfigBuilder {
        return new MapConfigBuilder(
            $mapConfigurationSource,
            $httpClient,
            new FrenchHolidayCalculator(),
            new MapConfigurationWarningLogger($logger),
            new PivotMapConfigurationValidator(Validation::createValidator()),
            new Clock(),
        );
    }
}
