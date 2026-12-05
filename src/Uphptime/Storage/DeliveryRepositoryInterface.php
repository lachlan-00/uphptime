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

namespace Uphptime\Storage;

use DateTimeImmutable;
use Uphptime\Notification\Delivery;
use Uphptime\Notification\DeliveryStatus;

// Deliveries (one per event and channel) and each channel's cursor into the event feed.
interface DeliveryRepositoryInterface
{
    // The id of the last event already turned into deliveries for this channel, or null for a channel not seen before.
    public function cursor(string $channel): ?int;

    // Pending or failed deliveries whose next attempt is due, oldest event first, at most $limit.
    /** @return Delivery[] */
    public function due(DateTimeImmutable $now, int $limit): array;

    // Stores the delivery and returns it with its id, or null when that event already has a delivery on that channel.
    public function enqueue(Delivery $delivery): ?Delivery;

    // The delivery of one event on one channel, or null.
    public function find(int $eventId, string $channel): ?Delivery;

    // Whether an earlier event of the same site is still waiting (pending or failed) on that channel.
    public function hasUnfinishedBefore(string $channel, string $siteId, int $eventId): bool;

    // Removes deliveries created before $cutoff, whatever their status, and returns how many were removed; cursors are kept.
    public function pruneBefore(DateTimeImmutable $cutoff): int;

    // The newest deliveries with one of these statuses (all statuses when empty), newest first, at most $limit.
    /**
     * @param DeliveryStatus[] $statuses
     * @return Delivery[]
     */
    public function recent(array $statuses, int $limit): array;

    // Writes back a delivery's status, attempts, next attempt time, error and sent time; a delivery that no longer exists is ignored.
    public function save(Delivery $delivery): void;

    public function setCursor(string $channel, int $eventId): void;
}
