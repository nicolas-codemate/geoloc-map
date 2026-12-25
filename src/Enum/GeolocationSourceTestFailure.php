<?php

declare(strict_types=1);

namespace App\Enum;

enum GeolocationSourceTestFailure: string
{
    case Unreachable = 'unreachable';
    case TlsCertificate = 'tls_certificate';
    case HttpStatus = 'http_status';
    case EmptyBody = 'empty_body';
    case NotJson = 'not_json';
    case JsonNeitherObjectNorList = 'json_neither_object_nor_list';
    case CoordinatePathNotFound = 'coordinate_path_not_found';
    case NonNumericValue = 'non_numeric_value';
    case CoordinateOutOfRange = 'coordinate_out_of_range';
}
