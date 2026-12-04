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

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\EventRecorder;
use Uphptime\Site\CheckType;
use Uphptime\Site\Site;
use Uphptime\Site\SiteRuntimeState;
use Uphptime\Site\SiteState;
use Uphptime\Tests\Storage\InMemoryEventRepository;

final class EventRecorderTest extends TestCase
{
    public function testADownInsideMaintenanceIsNotReportedAndItsRecoveryIsSilent(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);

        self::assertNull($recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'self', null, true));
        self::assertNull($recorder->record($this->site(SiteState::Down), SiteState::Up, $this->at('00:20:00'), 'self', null, false));
        self::assertSame(0, $events->latestId());
    }

    public function testASiteStillDownAfterMaintenanceEndsIsReportedByTheNextCheck(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);
        $recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'self', null, true);

        $event = $recorder->record($this->site(SiteState::Down), SiteState::Down, $this->at('00:20:00'), 'self', 'bad_status', false);

        self::assertNotNull($event);
        self::assertSame(EventKind::Down, $event->kind);
    }

    public function testASiteStillDownIsNotReportedTwice(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);

        $recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'self', null, false);
        $second = $recorder->record($this->site(SiteState::Down), SiteState::Down, $this->at('00:15:00'), 'self', null, false);

        self::assertNull($second);
        self::assertSame(1, $events->latestId());
    }

    public function testASiteThatFailsAgainAfterRecoveringIsReportedDownAgain(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);
        $recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'self', null, false);
        $recorder->record($this->site(SiteState::Down), SiteState::Up, $this->at('00:20:00'), 'self', null, false);

        $event = $recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:30:00'), 'self', null, false);

        self::assertNotNull($event);
        self::assertSame(EventKind::Down, $event->kind);
        self::assertSame(3, $event->id);
    }

    public function testConfirmedDownIsReportedWithItsDetails(): void
    {
        $events = new InMemoryEventRepository();

        $event = (new EventRecorder($events))->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'peer-a', 'bad_status', false);

        self::assertNotNull($event);
        self::assertSame(1, $event->id);
        self::assertSame(EventKind::Down, $event->kind);
        self::assertSame('a', $event->siteId);
        self::assertSame(['prod'], $event->groups);
        self::assertSame('bad_status', $event->error);
        self::assertSame('peer-a', $event->source);
        self::assertNull($event->downSince);
    }

    public function testRecoveryFollowsAReportedDownWithItsDuration(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);
        $recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'self', 'bad_status', false);

        $event = $recorder->record($this->site(SiteState::Down), SiteState::Up, $this->at('00:25:30'), 'self', null, false);

        self::assertNotNull($event);
        self::assertSame(EventKind::Recovered, $event->kind);
        self::assertEquals($this->at('00:10:00'), $event->downSince);
        self::assertSame(930, $event->durationSeconds);
    }

    public function testRecoveryIsReportedOnlyOnce(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);
        $recorder->record($this->site(SiteState::Suspect), SiteState::Down, $this->at('00:10:00'), 'self', null, false);
        $recorder->record($this->site(SiteState::Down), SiteState::Up, $this->at('00:20:00'), 'self', null, false);

        self::assertNull($recorder->record($this->site(SiteState::Down), SiteState::Up, $this->at('00:20:01'), 'self', null, false));
        self::assertSame(2, $events->latestId());
    }

    public function testStatesThatAreNeitherDownNorARecoveryReportNothing(): void
    {
        $events   = new InMemoryEventRepository();
        $recorder = new EventRecorder($events);

        self::assertNull($recorder->record($this->site(SiteState::Up), SiteState::Up, $this->at('00:10:00'), 'self', null, false));
        self::assertNull($recorder->record($this->site(SiteState::Up), SiteState::Suspect, $this->at('00:10:00'), 'self', 'bad_status', false));
        self::assertNull($recorder->record($this->site(SiteState::Suspect), SiteState::Up, $this->at('00:10:00'), 'self', null, false));
        self::assertSame(0, $events->latestId());
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01T' . $time . '+00:00');
    }

    private function site(SiteState $status): Site
    {
        $created = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        return new Site('a', 'Site A', 'https://example.test/', null, null, CheckType::Http, null, null, null, true, $created, new SiteRuntimeState($status, 0, null, null, $created, null), groups: ['prod']);
    }
}
