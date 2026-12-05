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
use RuntimeException;
use Uphptime\Notification\Delivery;
use Uphptime\Storage\DeliveryRepositoryInterface;

// A delivery store that is down: every call fails.
final class ThrowingDeliveryRepository implements DeliveryRepositoryInterface
{
    public function cursor(string $channel): ?int
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function enqueue(Delivery $delivery): ?Delivery
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function find(int $eventId, string $channel): ?Delivery
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function hasUnfinishedBefore(string $channel, string $siteId, int $eventId): bool
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function pruneBefore(DateTimeImmutable $cutoff): int
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function recent(array $statuses, int $limit): array
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function save(Delivery $delivery): void
    {
        throw new RuntimeException('deliveries store is down');
    }

    public function setCursor(string $channel, int $eventId): void
    {
        throw new RuntimeException('deliveries store is down');
    }
}
