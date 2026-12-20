<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Controller\MapController;
use Psr\Link\LinkInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Under the CLI no early hints go out, so a test can only see what the map page asks for.
 */
final class EarlyHintsRecordingMapController extends MapController
{
    /**
     * @var list<list<LinkInterface>>
     */
    public array $linksOfEachEarlyHintsSent = [];

    protected function sendEarlyHints(iterable $links = [], ?Response $response = null): Response
    {
        $this->linksOfEachEarlyHintsSent[] = [...$links];

        return new Response();
    }

    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        return new Response();
    }
}
