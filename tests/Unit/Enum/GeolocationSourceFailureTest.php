<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\GeolocationSourceFailure;
use App\Exception\CoordinateOutOfRangeException;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

class GeolocationSourceFailureTest extends TestCase
{
    /**
     * @return iterable<string, array{Throwable, GeolocationSourceFailure}>
     */
    public static function throwableProvider(): iterable
    {
        yield 'client error status' => [new ClientException(self::createAnsweredResponse(401)), GeolocationSourceFailure::HttpStatus];
        yield 'server error status' => [new ServerException(self::createAnsweredResponse(503)), GeolocationSourceFailure::HttpStatus];
        yield 'response that is not JSON' => [new JsonException('Syntax error'), GeolocationSourceFailure::UnreadableResponse];
        yield 'connection failure' => [new TransportException('Could not resolve host'), GeolocationSourceFailure::Unreachable];
        yield 'coordinate path not found' => [InvalidCoordinatePathException::segmentNotFound('lat', 'data.lat', ['id']), GeolocationSourceFailure::CoordinatePathNotFound];
        yield 'non numeric coordinate' => [InvalidCoordinateException::nonNumericValues('abc', 'def'), GeolocationSourceFailure::InvalidCoordinate];
        yield 'coordinate out of range' => [CoordinateOutOfRangeException::latitudeOutOfRange(123, 2.1), GeolocationSourceFailure::InvalidCoordinate];
        yield 'any other error' => [new RuntimeException('Boom'), GeolocationSourceFailure::UnexpectedError];
        yield 'any other logic error' => [new LogicException('Boom'), GeolocationSourceFailure::UnexpectedError];
    }

    #[DataProvider('throwableProvider')]
    public function testThrowableIsClassifiedFromItsType(Throwable $throwable, GeolocationSourceFailure $expectedFailure): void
    {
        $this->assertSame($expectedFailure, GeolocationSourceFailure::fromThrowable($throwable));
    }

    public function testEveryCaseHasItsFrenchDescription(): void
    {
        $descriptions = array_map(
            static fn (GeolocationSourceFailure $failure): string => $failure->describeInFrench(401),
            GeolocationSourceFailure::cases(),
        );

        $this->assertSame(
            [
                'Injoignable',
                'Statut HTTP 401',
                'Réponse illisible',
                'Coordonnée introuvable dans la réponse',
                'Coordonnée invalide',
                'Erreur inattendue',
            ],
            $descriptions,
        );
    }

    public function testHttpStatusWithoutItsCodeIsStillDescribed(): void
    {
        $this->assertSame('Statut HTTP en erreur', GeolocationSourceFailure::HttpStatus->describeInFrench(null));
    }

    private static function createAnsweredResponse(int $statusCode): ResponseInterface
    {
        $response = new MockHttpClient(new MockResponse('', ['http_code' => $statusCode]))->request('GET', 'https://source.test/position');
        $response->getStatusCode();

        return $response;
    }
}
