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
use Uphptime\Notification\NotificationEvent;

// The append-only event feed; ids only ever increase, and are never reused after pruning.
interface EventRepositoryInterface
{
    // Events with an id strictly greater than $afterId, oldest first, at most $limit.
    /** @return NotificationEvent[] */
    public function after(int $afterId, int $limit): array;

    // Stores the event and returns it carrying its newly assigned id.
    public function append(NotificationEvent $event): NotificationEvent;

    // The most recent event for one site, or null when it has none.
    public function lastForSite(string $siteId): ?NotificationEvent;

    // The highest id ever assigned, or 0 when no event was ever stored.
    public function latestId(): int;

    // Removes events that occurred before $cutoff and returns how many were removed.
    public function pruneBefore(DateTimeImmutable $cutoff): int;
}
