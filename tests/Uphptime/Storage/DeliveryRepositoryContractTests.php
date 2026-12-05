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
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Storage\DeliveryRepositoryInterface;

// Behaviour every DeliveryRepositoryInterface implementation must share; the using class supplies a fresh, empty repository.
trait DeliveryRepositoryContractTests
{
    public function testASuppressedDeliveryIsFinalAndRoundTrips(): void
    {
        $repository = $this->repository();
        $down       = $repository->enqueue($this->delivery(10, 'hook', 'site-a'));
        self::assertNotNull($down);

        $repository->save($down->suppressed('Suppressed: recovered inside the flap window.'));

        $stored = $repository->find(10, 'hook');
        self::assertSame(DeliveryStatus::Suppressed, $stored?->status);
        self::assertSame('Suppressed: recovered inside the flap window.', $stored->lastError);
        self::assertSame(0, $stored->attempts);
        self::assertFalse($repository->hasUnfinishedBefore('hook', 'site-a', 11), 'a suppressed delivery no longer blocks');
        self::assertSame([], $repository->due(new DateTimeImmutable('2030-01-01T00:00:00+00:00'), 10));
        self::assertCount(1, $repository->recent([DeliveryStatus::Suppressed], 10));
        self::assertSame([], $repository->recent([DeliveryStatus::Dead, DeliveryStatus::Failed], 10));
    }

    public function testCursorsAreNullUntilSetAndKeptPerChannel(): void
    {
        $repository = $this->repository();

        self::assertNull($repository->cursor('hook'));

        $repository->setCursor('hook', 5);
        $repository->setCursor('other', 9);
        $repository->setCursor('hook', 7);

        self::assertSame(7, $repository->cursor('hook'));
        self::assertSame(9, $repository->cursor('other'));
        self::assertNull($repository->cursor('missing'));
    }

    public function testDueReturnsOnlyOpenDeliveriesWhoseTimeHasComeOldestEventFirst(): void
    {
        $repository = $this->repository();
        $now        = new DateTimeImmutable('2026-01-01T00:10:00+00:00');

        $late   = $repository->enqueue($this->delivery(12, 'hook', 'site-a'));
        $early  = $repository->enqueue($this->delivery(11, 'hook', 'site-b'));
        $future = $repository->enqueue($this->delivery(13, 'hook', 'site-c', nextAttemptAt: '2026-01-01T01:00:00+00:00'));
        $done   = $repository->enqueue($this->delivery(14, 'hook', 'site-d'));

        self::assertNotNull($late);
        self::assertNotNull($early);
        self::assertNotNull($future);
        self::assertNotNull($done);

        $repository->save($done->sent($now));

        self::assertSame([11, 12], array_map(static fn(Delivery $delivery): int => $delivery->eventId, $repository->due($now, 10)));
        self::assertCount(1, $repository->due($now, 1));
    }

    public function testEnqueueAssignsIncreasingIdsAndRoundTripsEveryField(): void
    {
        $repository = $this->repository();
        $first      = $repository->enqueue($this->delivery(10, 'hook', 'site-a'));
        $second     = $repository->enqueue($this->delivery(11, 'hook', 'site-a'));

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertGreaterThan(0, $first->id);
        self::assertGreaterThan($first->id, $second->id);

        $found = $repository->find(10, 'hook');

        self::assertNotNull($found);
        self::assertSame($first->id, $found->id);
        self::assertSame(10, $found->eventId);
        self::assertSame('hook', $found->channel);
        self::assertSame('site-a', $found->siteId);
        self::assertSame(DeliveryStatus::Pending, $found->status);
        self::assertSame(0, $found->attempts);
        self::assertSame('2026-01-01T00:00:00+00:00', $found->nextAttemptAt->format('c'));
        self::assertSame('2026-01-01T00:00:00+00:00', $found->createdAt->format('c'));
        self::assertNull($found->lastError);
        self::assertNull($found->sentAt);
    }

    public function testEnqueueIsIdempotentPerEventAndChannel(): void
    {
        $repository = $this->repository();

        self::assertNotNull($repository->enqueue($this->delivery(10, 'hook', 'site-a')));
        self::assertNull($repository->enqueue($this->delivery(10, 'hook', 'site-a')));
        self::assertNotNull($repository->enqueue($this->delivery(10, 'other', 'site-a')));
        self::assertCount(2, $repository->recent([], 10));
    }

    public function testFindReturnsNullForAnUnknownDelivery(): void
    {
        self::assertNull($this->repository()->find(1, 'hook'));
    }

    public function testHasUnfinishedBeforeOnlyCountsEarlierOpenDeliveriesOfTheSameSiteAndChannel(): void
    {
        $repository = $this->repository();
        $down       = $repository->enqueue($this->delivery(10, 'hook', 'site-a'));
        self::assertNotNull($down);

        self::assertTrue($repository->hasUnfinishedBefore('hook', 'site-a', 11));
        self::assertFalse($repository->hasUnfinishedBefore('hook', 'site-a', 10), 'the delivery itself is not "before"');
        self::assertFalse($repository->hasUnfinishedBefore('hook', 'site-b', 11), 'another site');
        self::assertFalse($repository->hasUnfinishedBefore('other', 'site-a', 11), 'another channel');

        $repository->save($down->failed('boom', new DateTimeImmutable('2026-01-01T00:01:00+00:00')));
        self::assertTrue($repository->hasUnfinishedBefore('hook', 'site-a', 11), 'a failed delivery waiting for its retry still counts');

        $repository->save($down->failed('boom', null));
        self::assertFalse($repository->hasUnfinishedBefore('hook', 'site-a', 11), 'a dead delivery no longer blocks');

        $repository->save($down->sent(new DateTimeImmutable('2026-01-01T00:02:00+00:00')));
        self::assertFalse($repository->hasUnfinishedBefore('hook', 'site-a', 11));
    }

    public function testPruneRemovesOldDeliveriesButKeepsCursorsAndNeverReusesIds(): void
    {
        $repository = $this->repository();
        $repository->setCursor('hook', 12);
        $old   = $repository->enqueue($this->delivery(10, 'hook', 'site-a', createdAt: '2026-01-01T00:00:00+00:00'));
        $fresh = $repository->enqueue($this->delivery(11, 'hook', 'site-a', createdAt: '2026-01-03T00:00:00+00:00'));
        self::assertNotNull($old);
        self::assertNotNull($fresh);

        self::assertSame(1, $repository->pruneBefore(new DateTimeImmutable('2026-01-02T00:00:00+00:00')));
        self::assertNull($repository->find(10, 'hook'));
        self::assertNotNull($repository->find(11, 'hook'));
        self::assertSame(12, $repository->cursor('hook'));

        self::assertSame(0, $repository->pruneBefore(new DateTimeImmutable('2026-01-02T00:00:00+00:00')));
    }

    public function testRecentFiltersByStatusNewestFirstAndHonoursTheLimit(): void
    {
        $repository = $this->repository();
        $a          = $repository->enqueue($this->delivery(10, 'hook', 'site-a'));
        $b          = $repository->enqueue($this->delivery(11, 'hook', 'site-a'));
        $c          = $repository->enqueue($this->delivery(12, 'hook', 'site-a'));
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNotNull($c);

        $repository->save($b->sent(new DateTimeImmutable('2026-01-01T00:02:00+00:00')));

        self::assertSame([12, 11, 10], array_map(static fn(Delivery $delivery): int => $delivery->eventId, $repository->recent([], 10)));
        self::assertSame([12, 10], array_map(static fn(Delivery $delivery): int => $delivery->eventId, $repository->recent([DeliveryStatus::Pending], 10)));
        self::assertSame([11], array_map(static fn(Delivery $delivery): int => $delivery->eventId, $repository->recent([DeliveryStatus::Sent, DeliveryStatus::Dead], 10)));
        self::assertCount(2, $repository->recent([], 2));
    }

    public function testSaveStoresTheOutcomeOfAnAttempt(): void
    {
        $repository = $this->repository();
        $stored     = $repository->enqueue($this->delivery(10, 'hook', 'site-a'));
        self::assertNotNull($stored);

        $repository->save($stored->failed('http_503', new DateTimeImmutable('2026-01-01T00:01:00+00:00')));
        $failed = $repository->find(10, 'hook');

        self::assertSame(DeliveryStatus::Failed, $failed?->status);
        self::assertSame(1, $failed->attempts);
        self::assertSame('http_503', $failed->lastError);
        self::assertSame('2026-01-01T00:01:00+00:00', $failed->nextAttemptAt->format('c'));

        $repository->save($failed->sent(new DateTimeImmutable('2026-01-01T00:02:00+00:00')));
        $sent = $repository->find(10, 'hook');

        self::assertSame(DeliveryStatus::Sent, $sent?->status);
        self::assertSame(2, $sent->attempts);
        self::assertNull($sent->lastError);
        self::assertSame('2026-01-01T00:02:00+00:00', $sent->sentAt?->format('c'));
    }

    public function testSavingADeliveryThatNoLongerExistsDoesNothing(): void
    {
        $repository = $this->repository();

        $repository->save($this->delivery(10, 'hook', 'site-a')->withId(99));

        self::assertSame([], $repository->recent([], 10));
    }

    abstract protected function repository(): DeliveryRepositoryInterface;

    private function delivery(int $eventId, string $channel, string $siteId, string $nextAttemptAt = '2026-01-01T00:00:00+00:00', string $createdAt = '2026-01-01T00:00:00+00:00'): Delivery
    {
        $event = new NotificationEvent($eventId, EventKind::Down, $siteId, 'Site ' . $siteId, [], new DateTimeImmutable($createdAt), null, null, null, 'self');

        return new Delivery(0, $event->id, $channel, $event->siteId, DeliveryStatus::Pending, 0, new DateTimeImmutable($nextAttemptAt), null, new DateTimeImmutable($createdAt));
    }
}
