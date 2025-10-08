<?php

declare(strict_types=1);

namespace App\Infrastructure\ApiFootball;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use function array_filter;
use function config;
use function is_array;
use function rtrim;

final class ApiClient
{
    private readonly HttpFactory $http;

    private readonly string $baseUrl;

    private readonly string $apiKey;

    public function __construct(HttpFactory $http)
    {
        $this->http = $http;
        $this->baseUrl = rtrim((string) config('services.apifootball.host', 'https://v3.football.api-sports.io'), '/');
        $this->apiKey = (string) config('services.apifootball.key', '');
    }

    /**
     * @param array<string, mixed> $query
     * @return array<int|string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        $filteredQuery = array_filter(
            $query,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );

        $response = $this->http
            ->acceptJson()
            ->withHeaders([
                'x-apisports-key' => $this->apiKey,
            ])
            ->get($this->baseUrl . $path, $filteredQuery);

        $response->throw();

        return $this->extractPayload($response);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function extractPayload(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            return [];
        }

        $payload = $body['response'] ?? $body;

        if (is_array($payload)) {
            return $payload;
        }

        return [];
    }
}
