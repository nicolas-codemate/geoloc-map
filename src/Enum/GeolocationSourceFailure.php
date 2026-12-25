<?php

declare(strict_types=1);

namespace App\Enum;

use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Why the last call of a geolocation source failed, as far as the public page can tell without reading an exception message.
 */
enum GeolocationSourceFailure: string
{
    case Unreachable = 'unreachable';
    case HttpStatus = 'http_status';
    case UnreadableResponse = 'unreadable_response';
    case CoordinatePathNotFound = 'coordinate_path_not_found';
    case InvalidCoordinate = 'invalid_coordinate';
    case UnexpectedError = 'unexpected_error';

    public static function fromThrowable(Throwable $exception): self
    {
        return match (true) {
            $exception instanceof HttpExceptionInterface => self::HttpStatus,
            $exception instanceof DecodingExceptionInterface => self::UnreadableResponse,
            $exception instanceof TransportExceptionInterface => self::Unreachable,
            $exception instanceof InvalidCoordinatePathException => self::CoordinatePathNotFound,
            $exception instanceof InvalidCoordinateException => self::InvalidCoordinate,
            default => self::UnexpectedError,
        };
    }

    public function describeInFrench(?int $httpStatusCode): string
    {
        return match ($this) {
            self::Unreachable => 'Injoignable',
            self::HttpStatus => null === $httpStatusCode ? 'Statut HTTP en erreur' : sprintf('Statut HTTP %d', $httpStatusCode),
            self::UnreadableResponse => 'Réponse illisible',
            self::CoordinatePathNotFound => 'Coordonnée introuvable dans la réponse',
            self::InvalidCoordinate => 'Coordonnée invalide',
            self::UnexpectedError => 'Erreur inattendue',
        };
    }
}
