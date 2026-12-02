<?php

namespace App\Drive;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class RemoteStorage implements StorageProviderInterface
{
    abstract protected function provider(): string;

    protected function http(): PendingRequest
    {
        if (Cache::has('drive:cooldown:'.$this->provider())) {
            throw new RuntimeException('Provider rate limited');
        }
        return Http::connectTimeout(5)->timeout(20)->withoutRedirecting();
    }

    protected function verify(Response $response, bool $allowMissing = false): Response
    {
        if ($response->status() === 429) {
            $delay = $response->header('Retry-After') ?: $response->json('parameters.retry_after') ?: $response->json('retry_after') ?: 5;
            Cache::put('drive:cooldown:'.$this->provider(), true, is_numeric($delay) ? max(1, (int) ceil((float) $delay)) : 5);
        }
        if (!$response->successful() && !($allowMissing && $response->status() === 404)) {
            throw new RuntimeException('Provider request failed ('.$response->status().')');
        }
        return $response;
    }
}
