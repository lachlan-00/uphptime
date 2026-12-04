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

namespace Uphptime\Tests\Api;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Uphptime\Api\PullerAuthMiddleware;
use Uphptime\Api\Security\RateLimiterInterface;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Puller\PullerToken;
use Uphptime\Tests\Storage\InMemoryPullerRepository;
use Uphptime\Tests\Support\FakeClock;

final class PullerAuthMiddlewareTest extends TestCase
{
    private InMemoryPullerRepository $pullers;
    private string $token;

    /** @return array<string, array{?string}> */
    public static function rejectedAuthorizations(): array
    {
        $secret = str_repeat('a', 43);

        return [
            'no header' => [null],
            'not bearer' => ['Basic abc'],
            'malformed token' => ['Bearer nonsense'],
            'unknown key id' => ['Bearer uph_000000000000.' . $secret],
        ];
    }

    public function testADisabledPullerIsRejected(): void
    {
        $puller = $this->pullers->find('runbook');
        self::assertNotNull($puller);
        $this->pullers->save($puller->withSettings($puller->label, false, [], [], null));

        self::assertSame(401, $this->middleware()->process($this->request('Bearer ' . $this->token), new FakeRequestHandler())->getStatusCode());
    }

    public function testAnExpiredKeyIsRejected(): void
    {
        $puller = $this->pullers->find('runbook');
        self::assertNotNull($puller);
        $this->pullers->save($puller->withKeys(array_map(static fn(PullerKey $key): PullerKey => $key->withExpiresAt(new DateTimeImmutable('2025-12-31T00:00:00+00:00')), $puller->keys)));

        self::assertSame(401, $this->middleware()->process($this->request('Bearer ' . $this->token), new FakeRequestHandler())->getStatusCode());
    }

    public function testAnOverLimitPullerGetsA429WithRetryAfter(): void
    {
        $handler = new FakeRequestHandler();

        $response = $this->middleware($this->pullers, allowed: false)->process($this->request('Bearer ' . $this->token), $handler);

        self::assertFalse($handler->wasCalled);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('60', $response->getHeaderLine('Retry-After'));
    }

    public function testAPullerWithoutTheEventsScopeIsRejected(): void
    {
        $pullers = new InMemoryPullerRepository();
        $token   = $this->addPuller($pullers, 'no-scope', []);

        self::assertSame(401, $this->middleware($pullers)->process($this->request('Bearer ' . $token), new FakeRequestHandler())->getStatusCode());
    }

    public function testAValidKeyReachesTheHandlerWithItsPullerAndKeyId(): void
    {
        $handler = new FakeRequestHandler();

        $response = $this->middleware()->process($this->request('Bearer ' . $this->token), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($handler->wasCalled);
        $puller = $handler->receivedRequest?->getAttribute(PullerAuthMiddleware::ATTRIBUTE_PULLER);
        self::assertInstanceOf(Puller::class, $puller);
        self::assertSame('runbook', $puller->id);
        self::assertSame(PullerToken::parse($this->token)['keyId'] ?? null, $handler->receivedRequest->getAttribute(PullerAuthMiddleware::ATTRIBUTE_KEY_ID));
    }

    public function testAWrongSecretForAKnownKeyIdIsRejected(): void
    {
        $keyId = PullerToken::parse($this->token)['keyId'] ?? '';

        $response = $this->middleware()->process($this->request('Bearer uph_' . $keyId . '.' . str_repeat('b', 43)), new FakeRequestHandler());

        self::assertSame(401, $response->getStatusCode());
    }

    /** @dataProvider rejectedAuthorizations */
    public function testEveryCredentialFailureIsTheSameUnauthorizedResponse(?string $authorization): void
    {
        $handler = new FakeRequestHandler();

        $response = $this->middleware()->process($this->request($authorization), $handler);

        self::assertFalse($handler->wasCalled);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"error":"unauthorized"}', (string) $response->getBody());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
    }

    public function testTheRateLimitIsKeyedAndSizedPerPuller(): void
    {
        $limiter = new class implements RateLimiterInterface {
            /** @var array<int, array{string, int}> */
            public array $calls = [];

            public function allow(string $keyId, DateTimeImmutable $now, int $limitPerMinute): bool
            {
                $this->calls[] = [$keyId, $limitPerMinute];

                return true;
            }
        };
        $pullers = new InMemoryPullerRepository();
        $token   = $this->addPuller($pullers, 'limited', [Puller::SCOPE_EVENTS_READ], 5);

        $this->middleware($pullers, $limiter)->process($this->request('Bearer ' . $token), new FakeRequestHandler());

        self::assertSame([['puller_' . (PullerToken::parse($token)['keyId'] ?? ''), 5]], $limiter->calls);
    }

    protected function setUp(): void
    {
        $this->pullers = new InMemoryPullerRepository();
        $this->token   = $this->addPuller($this->pullers, 'runbook');
    }

    /** @param string[] $scopes */
    private function addPuller(InMemoryPullerRepository $pullers, string $id, array $scopes = [Puller::SCOPE_EVENTS_READ], ?int $rateLimit = null): string
    {
        $generated = PullerToken::generate();
        $pullers->save(new Puller($id, $id, true, $scopes, [], [], $rateLimit, [new PullerKey($generated['keyId'], $generated['hash'], true, new DateTimeImmutable('2026-01-01T00:00:00+00:00'))]));

        return $generated['token'];
    }

    private function middleware(?InMemoryPullerRepository $pullers = null, ?RateLimiterInterface $limiter = null, bool $allowed = true): PullerAuthMiddleware
    {
        $limiter ??= new class ($allowed) implements RateLimiterInterface {
            public function __construct(private readonly bool $allowed) {}

            public function allow(string $keyId, DateTimeImmutable $now, int $limitPerMinute): bool
            {
                return $this->allowed;
            }
        };

        return new PullerAuthMiddleware($pullers ?? $this->pullers, $limiter, new FakeClock('2026-01-02T00:00:00+00:00'), new ResponseFactory());
    }

    private function request(?string $authorization): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/events/v1/feed');

        return $authorization === null ? $request : $request->withHeader('Authorization', $authorization);
    }
}
