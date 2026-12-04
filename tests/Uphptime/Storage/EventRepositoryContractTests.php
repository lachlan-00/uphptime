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
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Storage\EventRepositoryInterface;

// Behaviour every EventRepositoryInterface implementation must share; the using class supplies a fresh, empty repository.
trait EventRepositoryContractTests
{
    public function testAfterReturnsOnlyLaterEventsOldestFirstAndHonoursTheLimit(): void
    {
        $repository = $this->repository();
        $ids        = [];
        foreach (['a', 'b', 'c', 'd'] as $siteId) {
            $ids[] = $repository->append($this->event($siteId, EventKind::Down, '2026-01-01T00:00:00+00:00'))->id;
        }

        self::assertSame([$ids[2], $ids[3]], array_map(static fn(NotificationEvent $event): int => $event->id, $repository->after($ids[1], 10)));
        self::assertSame([$ids[0], $ids[1]], array_map(static fn(NotificationEvent $event): int => $event->id, $repository->after(0, 2)));
        self::assertSame([], $repository->after($ids[3], 10));
    }

    public function testAppendAssignsIncreasingIdsAndRoundTripsEveryField(): void
    {
        $repository = $this->repository();
        $first      = $repository->append($this->event('site-a', EventKind::Down, '2026-01-01T00:00:00+00:00', error: 'http_503', groups: ['prod', 'web']));
        $second     = $repository->append($this->event('site-a', EventKind::Recovered, '2026-01-01T00:10:00+00:00', downSince: '2026-01-01T00:00:00+00:00', duration: 600));

        self::assertGreaterThan(0, $first->id);
        self::assertGreaterThan($first->id, $second->id);

        $stored = $repository->after(0, 10);

        self::assertCount(2, $stored);
        self::assertSame($first->id, $stored[0]->id);
        self::assertSame(EventKind::Down, $stored[0]->kind);
        self::assertSame('Site site-a', $stored[0]->siteName);
        self::assertSame(['prod', 'web'], $stored[0]->groups);
        self::assertSame('http_503', $stored[0]->error);
        self::assertSame('self', $stored[0]->source);
        self::assertSame('2026-01-01T00:00:00+00:00', $stored[0]->occurredAt->format('c'));
        self::assertNull($stored[0]->downSince);
        self::assertNull($stored[0]->durationSeconds);
        self::assertSame('2026-01-01T00:00:00+00:00', $stored[1]->downSince?->format('c'));
        self::assertSame(600, $stored[1]->durationSeconds);
        self::assertNull($stored[1]->error);
    }

    public function testLastForSiteReturnsTheNewestEventOfThatSiteOnly(): void
    {
        $repository = $this->repository();
        $repository->append($this->event('site-a', EventKind::Down, '2026-01-01T00:00:00+00:00'));
        $repository->append($this->event('site-b', EventKind::Down, '2026-01-01T00:01:00+00:00'));
        $recovered = $repository->append($this->event('site-a', EventKind::Recovered, '2026-01-01T00:02:00+00:00'));

        self::assertSame($recovered->id, $repository->lastForSite('site-a')?->id);
        self::assertSame(EventKind::Down, $repository->lastForSite('site-b')?->kind);
        self::assertNull($repository->lastForSite('site-c'));
    }

    public function testLatestIdIsZeroWhenEmptyAndTracksTheNewestEvent(): void
    {
        $repository = $this->repository();

        self::assertSame(0, $repository->latestId());

        $stored = $repository->append($this->event('site-a', EventKind::Down, '2026-01-01T00:00:00+00:00'));

        self::assertSame($stored->id, $repository->latestId());
    }

    public function testPruneRemovesOldEventsAndIdsAreNeverReusedAfterwards(): void
    {
        $repository = $this->repository();
        $old        = $repository->append($this->event('site-a', EventKind::Down, '2026-01-01T00:00:00+00:00'));
        $newest     = $repository->append($this->event('site-b', EventKind::Down, '2026-01-02T00:00:00+00:00'));

        self::assertSame(1, $repository->pruneBefore(new DateTimeImmutable('2026-01-01T12:00:00+00:00')));
        self::assertSame([$newest->id], array_map(static fn(NotificationEvent $event): int => $event->id, $repository->after(0, 10)));
        self::assertNull($repository->lastForSite('site-a'));

        // Even when every event is older than the cutoff, the newest id must survive so cursors never go backwards.
        $repository->pruneBefore(new DateTimeImmutable('2027-01-01T00:00:00+00:00'));

        self::assertSame($newest->id, $repository->latestId());

        $next = $repository->append($this->event('site-c', EventKind::Down, '2027-01-02T00:00:00+00:00'));

        self::assertGreaterThan($newest->id, $next->id);
        self::assertGreaterThan($old->id, $next->id);
    }

    public function testPruneWithNothingOldRemovesNothing(): void
    {
        $repository = $this->repository();
        $repository->append($this->event('site-a', EventKind::Down, '2026-01-02T00:00:00+00:00'));

        self::assertSame(0, $repository->pruneBefore(new DateTimeImmutable('2026-01-01T00:00:00+00:00')));
        self::assertCount(1, $repository->after(0, 10));
    }

    abstract protected function repository(): EventRepositoryInterface;

    /** @param string[] $groups */
    private function event(string $siteId, EventKind $kind, string $occurredAt, ?string $error = null, array $groups = [], ?string $downSince = null, ?int $duration = null): NotificationEvent
    {
        return new NotificationEvent(
            0,
            $kind,
            $siteId,
            'Site ' . $siteId,
            $groups,
            new DateTimeImmutable($occurredAt),
            $downSince === null ? null : new DateTimeImmutable($downSince),
            $duration,
            $error,
            'self',
        );
    }
}
