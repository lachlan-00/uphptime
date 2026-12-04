<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Lachlan de Waard <lachlan.00@gmail.com>, 2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Uphptime\Api;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Uphptime\Api\Security\RateLimiterInterface;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerToken;
use Uphptime\Storage\PullerRepositoryInterface;
use Uphptime\Support\ClockInterface;

// Authenticates a puller's bearer key for the event feed; every credential failure is the same 401 so a caller cannot tell which part was wrong.
final class PullerAuthMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE_KEY_ID = 'uphptime.puller_key_id';

    public const ATTRIBUTE_PULLER = 'uphptime.puller';

    private const DEFAULT_RATE_LIMIT_PER_MINUTE = 60;

    public function __construct(
        private readonly PullerRepositoryInterface $pullers,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly ClockInterface $clock,
        private readonly ResponseFactoryInterface $responseFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');
        $parsed = str_starts_with($header, 'Bearer ') ? PullerToken::parse(substr($header, 7)) : null;
        if ($parsed === null) {
            return $this->unauthorized();
        }

        $found = $this->pullers->findByKeyId($parsed['keyId']);

        // Hashing and comparing even for an unknown key id keeps the response time the same either way.
        $matches = hash_equals($found === null ? str_repeat('0', 64) : $found['key']->secretHash, PullerToken::hash($parsed['secret']));
        if ($found === null || !$matches) {
            return $this->unauthorized();
        }

        $now = $this->clock->now();
        if (!$found['puller']->enabled || !$found['key']->isUsableAt($now) || !$found['puller']->hasScope(Puller::SCOPE_EVENTS_READ)) {
            return $this->unauthorized();
        }

        if (!$this->rateLimiter->allow('puller_' . $found['key']->keyId, $now, $found['puller']->rateLimitPerMinute ?? self::DEFAULT_RATE_LIMIT_PER_MINUTE)) {
            return $this->json(429, ['error' => 'rate_limited'])->withHeader('Retry-After', (string) (60 - ($now->getTimestamp() % 60)));
        }

        return $handler->handle($request
            ->withAttribute(self::ATTRIBUTE_PULLER, $found['puller'])
            ->withAttribute(self::ATTRIBUTE_KEY_ID, $found['key']->keyId));
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }

    private function unauthorized(): ResponseInterface
    {
        return $this->json(401, ['error' => 'unauthorized'])->withHeader('WWW-Authenticate', 'Bearer');
    }
}
