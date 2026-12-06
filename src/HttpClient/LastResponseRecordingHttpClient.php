<?php

declare(strict_types=1);

namespace App\HttpClient;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class LastResponseRecordingHttpClient implements HttpClientInterface
{
    use DecoratorTrait {
        request as private requestWithoutRecording;
    }

    private ?ResponseInterface $lastResponse = null;

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->lastResponse = $this->requestWithoutRecording($method, $url, $options);

        return $this->lastResponse;
    }

    public function getLastResponse(): ?ResponseInterface
    {
        return $this->lastResponse;
    }
}
