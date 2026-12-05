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
use Uphptime\Notification\Delivery;
use Uphptime\Storage\DeliveryRepositoryInterface;

// An in-memory DeliveryRepositoryInterface double; the contract tests keep it honest against the real backends.
final class InMemoryDeliveryRepository implements DeliveryRepositoryInterface
{
    /** @var array<string, int> */
    private array $cursors = [];

    /** @var array<int, Delivery> */
    private array $deliveries = [];

    private int $lastId = 0;

    public function cursor(string $channel): ?int
    {
        return $this->cursors[$channel] ?? null;
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        $due = array_filter($this->deliveries, static fn(Delivery $delivery): bool => !$delivery->status->isFinal() && $delivery->nextAttemptAt <= $now);
        usort($due, static fn(Delivery $a, Delivery $b): int => [$a->eventId, $a->id] <=> [$b->eventId, $b->id]);

        return array_slice($due, 0, max(0, $limit));
    }

    public function enqueue(Delivery $delivery): ?Delivery
    {
        if ($this->find($delivery->eventId, $delivery->channel) instanceof Delivery) {
            return null;
        }

        $stored                        = $delivery->withId(++$this->lastId);
        $this->deliveries[$stored->id] = $stored;

        return $stored;
    }

    public function find(int $eventId, string $channel): ?Delivery
    {
        foreach ($this->deliveries as $delivery) {
            if ($delivery->eventId === $eventId && $delivery->channel === $channel) {
                return $delivery;
            }
        }

        return null;
    }

    public function hasUnfinishedBefore(string $channel, string $siteId, int $eventId): bool
    {
        foreach ($this->deliveries as $delivery) {
            if ($delivery->channel === $channel && $delivery->siteId === $siteId && $delivery->eventId < $eventId && !$delivery->status->isFinal()) {
                return true;
            }
        }

        return false;
    }

    public function pruneBefore(DateTimeImmutable $cutoff): int
    {
        $before           = count($this->deliveries);
        $this->deliveries = array_filter($this->deliveries, static fn(Delivery $delivery): bool => $delivery->createdAt >= $cutoff);

        return $before - count($this->deliveries);
    }

    public function recent(array $statuses, int $limit): array
    {
        $found = array_filter($this->deliveries, static fn(Delivery $delivery): bool => $statuses === [] || in_array($delivery->status, $statuses, true));
        usort($found, static fn(Delivery $a, Delivery $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, max(0, $limit));
    }

    public function save(Delivery $delivery): void
    {
        if (isset($this->deliveries[$delivery->id])) {
            $this->deliveries[$delivery->id] = $delivery;
        }
    }

    public function setCursor(string $channel, int $eventId): void
    {
        $this->cursors[$channel] = $eventId;
    }
}
