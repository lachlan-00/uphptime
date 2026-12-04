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

namespace Uphptime\Api\Actions;

use DateTimeImmutable;
use DateTimeInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Uphptime\Api\ActionInterface;
use Uphptime\Api\PullerAuthMiddleware;
use Uphptime\Config\Config;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Puller\Puller;
use Uphptime\Storage\EventRepositoryInterface;
use Uphptime\Storage\PullerRepositoryInterface;
use Uphptime\Storage\SiteRepositoryInterface;
use Uphptime\Support\ClockInterface;

// The cursor-paged event feed, filtered to what the authenticated puller may read, with a status block so a poller can tell a quiet node from a stalled one.
final class EventFeedAction implements ActionInterface
{
    private const DEFAULT_LIMIT = 100;

    private const MAX_LIMIT = 500;

    // Bounds the work of one request when a puller's filters hide most events.
    private const MAX_SCANNED = 5000;

    public function __construct(
        private readonly EventRepositoryInterface $events,
        private readonly PullerRepositoryInterface $pullers,
        private readonly SiteRepositoryInterface $sites,
        private readonly ClockInterface $clock,
        private readonly Config $config,
        private readonly ResponseFactoryInterface $responseFactory,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $puller = $request->getAttribute(PullerAuthMiddleware::ATTRIBUTE_PULLER);
        $keyId  = $request->getAttribute(PullerAuthMiddleware::ATTRIBUTE_KEY_ID);
        if (!$puller instanceof Puller || !is_string($keyId)) {
            return $this->jsonResponse(401, ['error' => 'unauthorized']);
        }

        $query = $request->getQueryParams();
        $after = $this->integerParameter($query['after'] ?? null, 0, PHP_INT_MAX);
        $limit = $this->integerParameter($query['limit'] ?? null, self::DEFAULT_LIMIT, self::MAX_LIMIT);
        if ($after === null || $limit === null || $limit < 1) {
            return $this->jsonResponse(422, ['error' => $after === null ? 'invalid_after' : 'invalid_limit']);
        }

        $now      = $this->clock->now();
        $latestId = $this->events->latestId();

        // A cursor ahead of the newest id means the feed was reset (restored or migrated storage), so it restarts from the oldest event.
        $cursorReset        = $after > $latestId;
        [$matched, $cursor] = $this->collect($puller, $cursorReset ? 0 : $after, $limit);

        $this->pullers->recordSeen($puller->id, $keyId, $now, $after);

        return $this->jsonResponse(200, [
            'node_time' => $now->format(DateTimeInterface::ATOM),
            'latest_id' => $latestId,
            'cursor_reset' => $cursorReset,
            'next_after' => $cursor,
            'has_more' => $cursor < $latestId,
            'status' => $this->status(),
            'events' => array_map(static fn(NotificationEvent $event): array => $event->toArray(), $matched),
        ]);
    }

    // Scans past events the puller may not see, returning the visible ones and the id the next request should start after.
    /** @return array{0: NotificationEvent[], 1: int} */
    private function collect(Puller $puller, int $after, int $limit): array
    {
        $matched = [];
        $cursor  = $after;
        $scanned = 0;

        while (count($matched) < $limit && $scanned < self::MAX_SCANNED) {
            $batch = $this->events->after($cursor, $limit);

            foreach ($batch as $event) {
                $cursor = $event->id;
                $scanned++;

                if ($puller->allowsEvent($event)) {
                    $matched[] = $event;
                }

                if (count($matched) >= $limit) {
                    break 2;
                }
            }

            if (count($batch) < $limit) {
                break;
            }
        }

        return [$matched, $cursor];
    }

    private function integerParameter(mixed $value, int $default, int $max): ?int
    {
        if ($value === null) {
            return $default;
        }

        if (!is_string($value) || preg_match('/^\d{1,18}$/D', $value) !== 1) {
            return null;
        }

        return min((int) $value, $max);
    }

    /** @param array<string, mixed> $body */
    private function jsonResponse(int $status, array $body): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }

    // The newest check across enabled sites; a poller compares it with the interval to see whether checks are still running.
    /** @return array<string, mixed> */
    private function status(): array
    {
        $lastCheckAt = null;

        foreach ($this->sites->all() as $site) {
            $checkedAt = $site->state->lastCheckedAt;
            if ($site->enabled && $checkedAt instanceof DateTimeImmutable && (!$lastCheckAt instanceof DateTimeImmutable || $checkedAt > $lastCheckAt)) {
                $lastCheckAt = $checkedAt;
            }
        }

        return [
            'last_check_at' => $lastCheckAt?->format(DateTimeInterface::ATOM),
            'check_interval_seconds' => $this->config->checkIntervalSeconds,
            'stale_after_seconds' => $this->config->staleAfterSeconds,
        ];
    }
}
