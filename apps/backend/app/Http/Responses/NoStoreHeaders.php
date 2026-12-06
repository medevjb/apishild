<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Responses that carry a secret are sent with exactly `Cache-Control: no-store` (openapi
 * createApiKey/rotateApiKey/revokeApiKey). Symfony would append `, private` to any
 * directive set without public/private; no-store already forbids every cache.
 */
final class NoStoreHeaders extends ResponseHeaderBag
{
    public static function apply(JsonResponse $response): JsonResponse
    {
        $headers = new self($response->headers->allPreserveCaseWithoutCookies());

        foreach ($response->headers->getCookies() as $cookie) {
            $headers->setCookie($cookie);
        }

        $headers->set('Cache-Control', 'no-store');
        $response->headers = $headers;

        return $response;
    }

    protected function computeCacheControlValue(): string
    {
        if ($this->getCacheControlHeader() === 'no-store') {
            return 'no-store';
        }

        return parent::computeCacheControlValue();
    }
}
