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

use PHPUnit\Framework\TestCase;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;

final class NotificationDispatcherFlapWindowTest extends TestCase
{
    private const WINDOW = 120;

    private FakeClock $clock;
    private InMemoryDeliveryRepository $deliveries;
    private InMemoryEventRepository $events;
    private FakeChannelFactory $factory;

    public function testAChannelThatOnlyWantsDownsStillSuppressesAFlap(): void
    {
        $dispatcher = $this->dispatcher(['hook' => ['type' => 'fake', 'events' => ['down']]]);
        $down       = $this->down('a');
        $this->clock->advance('+30 seconds');
        $this->recovered('a');

        $summary = $dispatcher->run(30);

        self::assertSame(1, $summary->suppressed, 'only the down has a delivery on this channel');
        self::assertSame(DeliveryStatus::Suppressed, $this->deliveries->find($down, 'hook')?->status);
        self::assertSame([], $this->factory->channel('hook')->sentEventIds());
    }

    public function testADownIsHeldUntilTheWindowHasPassedThenSent(): void
    {
        $dispatcher = $this->dispatcher();
        $down       = $this->down('a');

        $held = $dispatcher->run(30);
        self::assertSame(0, $held->sent);
        self::assertSame(1, $held->held);
        self::assertSame([], $this->factory->channel('hook')->sentEventIds());

        $this->clock->advance('+119 seconds');
        self::assertSame(0, $dispatcher->run(30)->sent, 'still inside the window');

        $this->clock->advance('+1 seconds');
        self::assertSame(1, $dispatcher->run(30)->sent);
        self::assertSame([$down], $this->factory->channel('hook')->sentEventIds());
    }

    public function testADownThatHasAlreadyBeenTriedIsNotHeldAgain(): void
    {
        $dispatcher = $this->dispatcher();
        $down       = $this->down('a');
        $this->clock->advance('+121 seconds');
        $this->factory->channel('hook')->failNext(new \Uphptime\Notification\DeliveryFailedException('receiver down'));
        $dispatcher->run(30);
        self::assertSame(DeliveryStatus::Failed, $this->deliveries->find($down, 'hook')?->status);

        // The window only delays a first attempt; a retry goes by the normal backoff.
        $this->clock->advance('+61 seconds');
        $dispatcher->run(30);

        self::assertSame([$down], $this->factory->channel('hook')->sentEventIds());
    }

    public function testARecoveryAfterTheWindowIsSentAfterItsDown(): void
    {
        $dispatcher = $this->dispatcher();
        $down       = $this->down('a');
        $this->clock->advance('+121 seconds');
        $dispatcher->run(30);
        self::assertSame([$down], $this->factory->channel('hook')->sentEventIds());

        $recovered = $this->recovered('a');
        $dispatcher->run(30);

        self::assertSame([$down, $recovered], $this->factory->channel('hook')->sentEventIds());
    }

    public function testARecoveryExactlyAtTheEndOfTheWindowStillCounts(): void
    {
        $dispatcher = $this->dispatcher();
        $this->down('a');
        $this->clock->advance('+' . self::WINDOW . ' seconds');
        $this->recovered('a');

        self::assertSame(2, $dispatcher->run(30)->suppressed);
        self::assertSame([], $this->factory->channel('hook')->sentEventIds());
    }

    public function testARecoveryInsideTheWindowSuppressesBothAndLeavesTheFeedAlone(): void
    {
        $dispatcher = $this->dispatcher();
        $down       = $this->down('a');
        $this->clock->advance('+30 seconds');
        $recovered = $this->recovered('a');

        $summary = $dispatcher->run(30);

        self::assertSame(0, $summary->sent);
        self::assertSame(2, $summary->suppressed);
        self::assertSame(DeliveryStatus::Suppressed, $this->deliveries->find($down, 'hook')?->status);
        self::assertSame(DeliveryStatus::Suppressed, $this->deliveries->find($recovered, 'hook')?->status);
        self::assertStringContainsString('flap window', (string) $this->deliveries->find($down, 'hook')?->lastError);
        self::assertCount(2, $this->events->after(0, 10), 'the event feed still has both events');

        $this->clock->advance('+10 minutes');
        $later = $dispatcher->run(30);
        self::assertSame(0, $later->sent);
        self::assertSame(0, $later->suppressed);
        self::assertSame([], $this->factory->channel('hook')->sentEventIds());
    }

    public function testARecoveryJustAfterTheWindowDoesNotCount(): void
    {
        $dispatcher = $this->dispatcher();
        $down       = $this->down('a');
        $this->clock->advance('+' . (self::WINDOW + 1) . ' seconds');
        $recovered = $this->recovered('a');

        $summary = $dispatcher->run(30);

        self::assertSame(0, $summary->suppressed);
        self::assertSame([$down, $recovered], $this->factory->channel('hook')->sentEventIds());
    }

    public function testASecondFlapIsHeldOnItsOwnClock(): void
    {
        $dispatcher = $this->dispatcher();
        $this->down('a');
        $this->clock->advance('+30 seconds');
        $this->recovered('a');
        $dispatcher->run(30);

        $this->clock->advance('+10 seconds');
        $second = $this->down('a');
        self::assertSame(0, $dispatcher->run(30)->sent);

        $this->clock->advance('+121 seconds');
        $dispatcher->run(30);

        self::assertSame([$second], $this->factory->channel('hook')->sentEventIds());
    }

    public function testOtherSitesAreNotAffectedByAnotherSitesFlap(): void
    {
        $dispatcher = $this->dispatcher();
        $this->down('a');
        $b = $this->down('b');
        $this->clock->advance('+30 seconds');
        $this->recovered('a');

        $first = $dispatcher->run(30);
        self::assertSame(2, $first->suppressed);
        self::assertSame(1, $first->held, 'site b is still waiting out its own window');

        $this->clock->advance('+91 seconds');
        $dispatcher->run(30);
        self::assertSame([$b], $this->factory->channel('hook')->sentEventIds());
    }

    public function testWithoutAWindowEveryDownGoesAtOnce(): void
    {
        $dispatcher = $this->dispatcher(null, 0);
        $down       = $this->down('a');

        self::assertSame(1, $dispatcher->run(30)->sent);
        self::assertSame([$down], $this->factory->channel('hook')->sentEventIds());
    }

    protected function setUp(): void
    {
        $this->clock      = new FakeClock('2026-01-01T00:00:00+00:00');
        $this->deliveries = new InMemoryDeliveryRepository();
        $this->events     = new InMemoryEventRepository();
        $this->factory    = new FakeChannelFactory();
    }

    /** @param array<array-key, mixed>|null $channels */
    private function dispatcher(?array $channels = null, int $window = self::WINDOW): NotificationDispatcher
    {
        $dispatcher = new NotificationDispatcher($this->events, $this->deliveries, new ChannelRegistry($channels ?? ['hook' => ['type' => 'fake']], [$this->factory]), $this->clock, 10, [60, 300, 900, 3600], $window);
        $dispatcher->run(30); // first sight of the channel: its cursor starts at the newest event

        return $dispatcher;
    }

    private function down(string $siteId): int
    {
        return $this->events->append(new NotificationEvent(0, EventKind::Down, $siteId, 'Site ' . $siteId, [], $this->clock->now(), null, null, 'http_503', 'self'))->id;
    }

    private function recovered(string $siteId): int
    {
        return $this->events->append(new NotificationEvent(0, EventKind::Recovered, $siteId, 'Site ' . $siteId, [], $this->clock->now(), $this->clock->now(), 60, null, 'self'))->id;
    }
}
