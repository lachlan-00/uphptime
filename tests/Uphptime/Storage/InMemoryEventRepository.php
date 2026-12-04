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

namespace Uphptime\Tests\Storage;

use DateTimeImmutable;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Storage\EventRepositoryInterface;

// An in-memory EventRepositoryInterface double whose ids keep increasing after pruning, like the real backends.
final class InMemoryEventRepository implements EventRepositoryInterface
{
    /** @var array<int, NotificationEvent> */
    private array $events = [];

    private int $lastId = 0;

    public function after(int $afterId, int $limit): array
    {
        $events = array_filter($this->events, static fn(NotificationEvent $event): bool => $event->id > $afterId);
        ksort($events);

        return array_slice(array_values($events), 0, max(0, $limit));
    }

    public function append(NotificationEvent $event): NotificationEvent
    {
        $stored                    = $event->withId(++$this->lastId);
        $this->events[$stored->id] = $stored;

        return $stored;
    }

    public function lastForSite(string $siteId): ?NotificationEvent
    {
        $last = null;

        foreach ($this->events as $event) {
            if ($event->siteId === $siteId && ($last === null || $event->id > $last->id)) {
                $last = $event;
            }
        }

        return $last;
    }

    public function latestId(): int
    {
        return $this->lastId;
    }

    public function pruneBefore(DateTimeImmutable $cutoff): int
    {
        $before       = count($this->events);
        $this->events = array_filter($this->events, static fn(NotificationEvent $event): bool => $event->occurredAt >= $cutoff);

        return $before - count($this->events);
    }
}
