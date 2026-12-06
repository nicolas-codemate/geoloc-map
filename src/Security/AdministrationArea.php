<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;

final class AdministrationArea
{
    /**
     * The firewall pattern in config/packages/security.yaml repeats this regex. "\z" and not "$": "$" also
     * matches before a final new line. A map named "administrator" stays outside the area.
     */
    private const string PATH_PATTERN = '#^/admin(?:/|\z)#';

    /**
     * The path is decoded like the router does: "/%61dmin/login" reaches the admin routes, so it is in the area.
     */
    public static function containsRequest(Request $request): bool
    {
        $decodedPath = rawurldecode($request->getPathInfo());

        return 1 === preg_match(self::PATH_PATTERN, $decodedPath);
    }
}
