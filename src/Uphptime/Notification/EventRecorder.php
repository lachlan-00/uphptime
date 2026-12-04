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

namespace Uphptime\Notification;

use DateTimeImmutable;
use Uphptime\Site\Site;
use Uphptime\Site\SiteState;
use Uphptime\Storage\EventRepositoryInterface;

// Turns a confirmed state change into a feed event; the site's latest event is the only memory, so a retried or repeated call never double-reports.
final class EventRecorder
{
    public function __construct(private readonly EventRepositoryInterface $events) {}

    // Call before saving the new state: a crash in between is repaired by the next check, as the latest event already tells what was reported.
    public function record(Site $site, SiteState $stateAfter, DateTimeImmutable $at, string $source, ?string $error, bool $excludedByMaintenance): ?NotificationEvent
    {
        if ($stateAfter === SiteState::Down) {
            return $this->recordDown($site, $at, $source, $error, $excludedByMaintenance);
        }

        if ($stateAfter === SiteState::Up && $site->state->status === SiteState::Down) {
            return $this->recordRecovered($site, $at, $source);
        }

        return null;
    }

    // A down inside a maintenance window is not reported; one still down after the window ends is reported by the next check.
    private function recordDown(Site $site, DateTimeImmutable $at, string $source, ?string $error, bool $excludedByMaintenance): ?NotificationEvent
    {
        if ($excludedByMaintenance || $this->events->lastForSite($site->id)?->kind === EventKind::Down) {
            return null;
        }

        return $this->events->append(new NotificationEvent(0, EventKind::Down, $site->id, $site->name, $site->groups, $at, null, null, $error, $source));
    }

    // Only a site whose down was reported recovers; a down skipped for maintenance recovers silently.
    private function recordRecovered(Site $site, DateTimeImmutable $at, string $source): ?NotificationEvent
    {
        $last = $this->events->lastForSite($site->id);
        if (!$last instanceof NotificationEvent || $last->kind !== EventKind::Down) {
            return null;
        }

        return $this->events->append(new NotificationEvent(
            0,
            EventKind::Recovered,
            $site->id,
            $site->name,
            $site->groups,
            $at,
            $last->occurredAt,
            max(0, $at->getTimestamp() - $last->occurredAt->getTimestamp()),
            null,
            $source,
        ));
    }
}
