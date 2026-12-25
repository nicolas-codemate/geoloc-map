<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class ProgrammableHttpClient implements HttpClientInterface
{
    private ?HttpClientInterface $replacementClient = null;

    public function __construct(
        private HttpClientInterface $decoratedClient,
    ) {
    }

    /**
     * @param callable(string, string, array<string, mixed>): ResponseInterface $responder
     */
    public function respondWith(callable $responder): void
    {
        $this->replacementClient = new MockHttpClient($responder);
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->currentClient()->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->currentClient()->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        $clientWithOptions = clone $this;
        $clientWithOptions->decoratedClient = $this->decoratedClient->withOptions($options);
        $clientWithOptions->replacementClient = $this->replacementClient?->withOptions($options);

        return $clientWithOptions;
    }

    private function currentClient(): HttpClientInterface
    {
        return $this->replacementClient ?? $this->decoratedClient;
    }
}
