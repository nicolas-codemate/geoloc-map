<?php

declare(strict_types=1);

namespace App\Enum;

enum GeolocationSourceTestFailure: string
{
    case Unreachable = 'unreachable';
    case TlsCertificate = 'tls_certificate';
    case HttpStatus = 'http_status';
    case NotJson = 'not_json';
    case CoordinatePathNotFound = 'coordinate_path_not_found';
    case NonNumericValue = 'non_numeric_value';
}
