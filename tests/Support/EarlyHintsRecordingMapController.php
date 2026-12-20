<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Controller\MapController;
use Psr\Link\LinkInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Under the CLI no early hints go out and a 404 is a new response, so a test can only see what the map page asks for.
 */
final class EarlyHintsRecordingMapController extends MapController
{
    /**
     * @var list<list<LinkInterface>>
     */
    public array $linksOfEachEarlyHintsSent = [];

    /**
     * @var list<Response>
     */
    public array $responsesThatSentEarlyHints = [];

    /**
     * @var list<Response|null>
     */
    public array $responsesGivenToRender = [];

    protected function sendEarlyHints(iterable $links = [], ?Response $response = null): Response
    {
        $responseThatSentEarlyHints = $response ?? new Response();
        $this->linksOfEachEarlyHintsSent[] = [...$links];
        $this->responsesThatSentEarlyHints[] = $responseThatSentEarlyHints;

        return $responseThatSentEarlyHints;
    }

    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        $this->responsesGivenToRender[] = $response;

        return $response ?? new Response();
    }
}
