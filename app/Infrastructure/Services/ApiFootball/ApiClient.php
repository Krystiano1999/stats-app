<?php

namespace App\Infrastructure\Services\ApiFootball;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

final class ApiClient
{
    public function __construct(
        private readonly string $base = '',
        private readonly string $key  = '',
    ) {}

    public static function make(): self
    {
        return new self(
            base: (string) config('services.api_football.base'),
            key:  (string) config('services.api_football.key'),
        );
    }

    /**
     * @param array<string,mixed> $query
     * @return array<int|string,mixed>
     */
    public function get(string $path, array $query = []): array
    {
        $url = rtrim($this->base, '/') . '/' . ltrim($path, '/');

        try {
            $res = Http::withHeaders($this->headers())
                ->retry(2, 300)
                ->get($url, $query)
                ->throw();
        } catch (RequestException|ConnectionException $e) {
            throw new \RuntimeException("ApiFootball error on [$url]: " . $e->getMessage(), 0, $e);
        }

        return $res->json('response') ?? [];
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        $host = parse_url($this->base, PHP_URL_HOST) ?: '';

        if (str_contains($host, 'api-sports.io')) {
            // direct API-Sports
            return ['x-apisports-key' => $this->key];
        }

        // RapidAPI
        return [
            'x-rapidapi-host' => $host,
            'x-rapidapi-key'  => $this->key,
        ];
    }
}
