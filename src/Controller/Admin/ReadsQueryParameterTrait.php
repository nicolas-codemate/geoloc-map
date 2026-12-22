<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Component\HttpFoundation\Request;

/**
 * For a controller that falls back to a default when a parameter of its address is unreadable.
 */
trait ReadsQueryParameterTrait
{
    /**
     * InputBag::getString() answers 400 to a parameter sent as an array, such as `?week[]=1`.
     */
    private function readQueryParameterOrEmptyText(Request $request, string $parameterName): string
    {
        $parameterValue = $request->query->all()[$parameterName] ?? null;

        return is_string($parameterValue) ? $parameterValue : '';
    }
}
