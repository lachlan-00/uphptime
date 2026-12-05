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

namespace Uphptime\Tests\Notification;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TypeError;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;

final class NotificationDispatcherTest extends TestCase
{
    private FakeClock $clock;
    private InMemoryDeliveryRepository $deliveries;
    private InMemoryEventRepository $events;
    private FakeChannelFactory $factory;

    public function testABrokenChannelFailsOnItsOwnAndOthersStillDeliver(): void
    {
        $dispatcher = $this->dispatcher([
            'good' => ['type' => 'fake'],
            'bad' => ['type' => 'fake', 'broken' => true],
            'mystery' => ['type' => 'carrier-pigeon'],
        ]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');

        $summary = $dispatcher->run(30);

        self::assertSame([$eventId], $this->factory->channel('good')->sentEventIds());
        self::assertSame(1, $summary->sent);
        self::assertSame(1, $summary->retrying);
        self::assertStringContainsString('missing its secret', (string) $this->deliveries->find($eventId, 'bad')?->lastError);
        self::assertNull($this->deliveries->find($eventId, 'mystery'));
        self::assertArrayHasKey('mystery', $summary->channelErrors);
    }

    public function testAChannelSeenForTheFirstTimeStartsAtTheNewestEventAndNeverReplaysHistory(): void
    {
        $this->down('site-a');
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);

        $first = $dispatcher->run(30);

        self::assertSame(0, $first->enqueued);
        self::assertSame(1, $this->deliveries->cursor('hook'));
        self::assertSame([], $this->factory->channel('hook')->sent);

        $second = $this->down('site-b');
        $dispatcher->run(30);

        self::assertSame([$second], $this->factory->channel('hook')->sentEventIds());
    }

    public function testADeliveryWhoseEventWasPrunedIsAbandoned(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(new DeliveryFailedException('http_503'));
        $dispatcher->run(30);
        $this->events->pruneBefore($this->clock->now()->modify('+1 day'));

        $this->clock->advance('+60 seconds');
        $dispatcher->run(30);

        self::assertSame('The event no longer exists.', $this->deliveries->find($eventId, 'hook')?->lastError);
        self::assertSame(DeliveryStatus::Dead, $this->deliveries->find($eventId, 'hook')?->status);
    }

    public function testADisabledChannelQueuesNothingAndNeverReplaysWhenSwitchedBackOn(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);

        $disabled = $this->dispatcher(['hook' => ['type' => 'fake', 'enabled' => false]]);
        $this->down('site-a');
        $summary = $disabled->run(30);

        self::assertSame(0, $summary->enqueued);
        self::assertSame(1, $this->deliveries->cursor('hook'));

        $dispatcher->run(30);

        self::assertSame([], $this->factory->channel('hook')->sent);
    }

    public function testAFailedDeliveryIsRetriedAfterEachDelayThenGivesUp(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $channel = $this->factory->channel('hook');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $channel->failNext(new DeliveryFailedException('http_503'));
        }

        $expected = [[DeliveryStatus::Failed, 1, 60], [DeliveryStatus::Failed, 2, 300], [DeliveryStatus::Failed, 3, 900], [DeliveryStatus::Failed, 4, 3600], [DeliveryStatus::Dead, 5, 0]];

        foreach ($expected as [$status, $attempts, $delay]) {
            $summary = $dispatcher->run(30);
            $found   = $this->deliveries->find($eventId, 'hook');

            self::assertSame($status, $found?->status);
            self::assertSame($attempts, $found->attempts);
            self::assertSame('http_503', $found->lastError);
            self::assertSame($status === DeliveryStatus::Dead ? 1 : 0, $summary->dead);

            if ($delay > 0) {
                $this->clock->advance('+' . ($delay - 1) . ' seconds');
                $early = $dispatcher->run(30);
                self::assertSame(0, $early->retrying + $early->dead + $early->sent, 'not due a second early');
                $this->clock->advance('+1 second');
            }
        }

        self::assertSame([], $channel->sent);
    }

    public function testAnyThrowableFromAChannelIsContainedAndRetried(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(new TypeError('boom'));

        $summary = $dispatcher->run(30);

        self::assertSame(1, $summary->retrying);
        self::assertSame('TypeError: boom', $this->deliveries->find($eventId, 'hook')?->lastError);
    }

    public function testAPermanentFailureIsNotRetried(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(DeliveryFailedException::permanent('http_400'));

        $summary = $dispatcher->run(30);

        self::assertSame(1, $summary->dead);
        self::assertSame(DeliveryStatus::Dead, $this->deliveries->find($eventId, 'hook')?->status);
    }

    public function testARecoveryIsSentOnceTheDownBeforeItGaveUp(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $this->down('site-a');
        $recovered = $this->recovered('site-a');
        $this->factory->channel('hook')->failNext(DeliveryFailedException::permanent('http_400'));

        $summary = $dispatcher->run(30);

        self::assertSame(1, $summary->dead);
        self::assertSame(1, $summary->sent);
        self::assertSame([$recovered], $this->factory->channel('hook')->sentEventIds());
    }

    public function testARecoveryWaitsForTheDownBeforeItAndOtherSitesAreNotHeldUp(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $down      = $this->down('site-a');
        $otherDown = $this->down('site-b');
        $recovered = $this->recovered('site-a');
        $channel   = $this->factory->channel('hook');
        $channel->failNext(new DeliveryFailedException('http_503'));

        $first = $dispatcher->run(30);

        self::assertSame([$otherDown], $channel->sentEventIds());
        self::assertSame(1, $first->retrying);
        self::assertSame(1, $first->held);
        self::assertSame(DeliveryStatus::Pending, $this->deliveries->find($recovered, 'hook')?->status);

        $this->clock->advance('+60 seconds');
        $dispatcher->run(30);

        self::assertSame([$otherDown, $down, $recovered], $channel->sentEventIds());
    }

    public function testARetryAfterFromTheChannelLengthensTheWaitButNeverShortensItOrExceedsAnHour(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $channel = $this->factory->channel('hook');
        $cases   = [['site-a', 600, 600], ['site-b', 10, 60], ['site-c', 99_999, 3600], ['site-d', null, 60]];

        foreach ($cases as [$siteId]) {
            $this->down($siteId);
        }

        foreach ($cases as [, $retryAfter]) {
            $channel->failNext(new DeliveryFailedException('http_429', true, $retryAfter));
        }

        $dispatcher->run(30);

        foreach ($cases as $index => [, , $expectedDelay]) {
            $found = $this->deliveries->find($index + 1, 'hook');
            self::assertSame($this->clock->now()->modify('+' . $expectedDelay . ' seconds')->format('c'), $found?->nextAttemptAt->format('c'), 'case ' . $index);
        }
    }

    public function testARetrySucceedsAndRecordsWhenItWasSent(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(new DeliveryFailedException('timeout'));
        $dispatcher->run(30);

        $this->clock->advance('+60 seconds');
        $summary = $dispatcher->run(30);

        $found = $this->deliveries->find($eventId, 'hook');
        self::assertSame(1, $summary->sent);
        self::assertSame(DeliveryStatus::Sent, $found?->status);
        self::assertSame(2, $found->attempts);
        self::assertNull($found->lastError);
        self::assertSame('2026-01-01T00:01:00+00:00', $found->sentAt?->format('c'));
    }

    public function testASecondRunWithNothingNewDoesNothing(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $this->down('site-a');

        $dispatcher->run(30);
        $again = $dispatcher->run(30);

        self::assertSame(0, $again->enqueued);
        self::assertSame(0, $again->sent);
        self::assertCount(1, $this->factory->channel('hook')->sent);
    }

    public function testAStoredErrorIsOneLineAndShort(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(new RuntimeException("first\nsecond\r\n" . str_repeat('x', 2000)));

        $dispatcher->run(30);

        $error = $this->deliveries->find($eventId, 'hook')?->lastError;
        self::assertNotNull($error);
        self::assertLessThanOrEqual(500, mb_strlen($error));
        self::assertStringNotContainsString("\n", $error);
        self::assertStringStartsWith('RuntimeException: first second', $error);
    }

    public function testDeliveriesOfAChannelThatWasRemovedFromConfigAreAbandoned(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(new DeliveryFailedException('http_503'));
        $dispatcher->run(30);

        $this->clock->advance('+60 seconds');
        $summary = $this->dispatcher([])->run(30);

        $found = $this->deliveries->find($eventId, 'hook');
        self::assertSame(1, $summary->dead);
        self::assertSame(DeliveryStatus::Dead, $found?->status);
        self::assertSame('Channel is no longer configured.', $found->lastError);
    }

    public function testDeliveriesOfADisabledChannelAreLeftWaiting(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $eventId = $this->down('site-a');
        $this->factory->channel('hook')->failNext(new DeliveryFailedException('http_503'));
        $dispatcher->run(30);

        $this->clock->advance('+60 seconds');
        $summary = $this->dispatcher(['hook' => ['type' => 'fake', 'enabled' => false]])->run(30);

        self::assertSame(1, $summary->held);
        self::assertSame(DeliveryStatus::Failed, $this->deliveries->find($eventId, 'hook')?->status);
    }

    public function testOnlyEventsMatchingTheChannelFiltersAreQueued(): void
    {
        $dispatcher = $this->dispatcher([
            'all' => ['type' => 'fake'],
            'prod-down' => ['type' => 'fake', 'groups' => ['prod'], 'events' => ['down']],
        ]);
        $dispatcher->run(30);

        $prodDown     = $this->down('site-a', ['prod']);
        $stagingDown  = $this->down('site-b', ['staging']);
        $prodRecovery = $this->recovered('site-a', ['prod']);
        $dispatcher->run(30);

        self::assertSame([$prodDown, $stagingDown, $prodRecovery], $this->factory->channel('all')->sentEventIds());
        self::assertSame([$prodDown], $this->factory->channel('prod-down')->sentEventIds());
    }

    public function testSendTestSendsAMarkedEventWithoutQueueingAnything(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);

        $dispatcher->sendTest('hook');

        $sent = $this->factory->channel('hook')->sent;
        self::assertCount(1, $sent);
        self::assertSame('notify:test', $sent[0]->source);
        self::assertSame(EventKind::Recovered, $sent[0]->kind);
        self::assertSame(0, $sent[0]->id);
        self::assertSame([], $this->deliveries->recent([], 10));
        self::assertSame(0, $this->events->latestId());
    }

    public function testSendTestToAnUnknownChannelThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->dispatcher([])->sendTest('ghost');
    }

    public function testTheTimeBudgetStopsSendingAndTheRestWaitsForTheNextRun(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake']]);
        $dispatcher->run(30);
        $ids     = [$this->down('site-a'), $this->down('site-b'), $this->down('site-c')];
        $channel = $this->factory->channel('hook');
        $channel->onSend(fn() => $this->clock->advance('+3 seconds'));

        $summary = $dispatcher->run(5);

        self::assertTrue($summary->budgetExhausted);
        self::assertSame(2, $summary->sent);
        self::assertSame([5, 2], $channel->timeouts, 'each send may only use what is left of the budget');

        $next = $dispatcher->run(5);

        self::assertFalse($next->budgetExhausted);
        self::assertSame($ids, $channel->sentEventIds());
    }

    protected function setUp(): void
    {
        $this->clock      = new FakeClock('2026-01-01T00:00:00+00:00');
        $this->deliveries = new InMemoryDeliveryRepository();
        $this->events     = new InMemoryEventRepository();
        $this->factory    = new FakeChannelFactory();
    }

    /** @param array<array-key, mixed> $channels */
    private function dispatcher(array $channels): NotificationDispatcher
    {
        return new NotificationDispatcher($this->events, $this->deliveries, new ChannelRegistry($channels, [$this->factory]), $this->clock, 10);
    }

    /** @param string[] $groups */
    private function down(string $siteId, array $groups = []): int
    {
        return $this->events->append(new \Uphptime\Notification\NotificationEvent(0, EventKind::Down, $siteId, 'Site ' . $siteId, $groups, $this->clock->now(), null, null, 'http_503', 'self'))->id;
    }

    /** @param string[] $groups */
    private function recovered(string $siteId, array $groups = []): int
    {
        return $this->events->append(new \Uphptime\Notification\NotificationEvent(0, EventKind::Recovered, $siteId, 'Site ' . $siteId, $groups, $this->clock->now(), $this->clock->now(), 60, null, 'self'))->id;
    }
}
