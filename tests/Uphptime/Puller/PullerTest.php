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

namespace Uphptime\Tests\Puller;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;

final class PullerTest extends TestCase
{
    public function testAKeyIsUnusableWhenDisabledOrExpired(): void
    {
        $now = new DateTimeImmutable('2026-01-02T00:00:00+00:00');

        self::assertTrue($this->key(true, null)->isUsableAt($now));
        self::assertFalse($this->key(false, null)->isUsableAt($now));
        self::assertTrue($this->key(true, new DateTimeImmutable('2026-01-02T00:00:01+00:00'))->isUsableAt($now));
        self::assertFalse($this->key(true, $now)->isUsableAt($now));
    }

    public function testAPullerWithNoFiltersSeesEveryEvent(): void
    {
        self::assertTrue($this->puller()->allowsEvent($this->event(EventKind::Down, ['prod'])));
        self::assertTrue($this->puller()->allowsEvent($this->event(EventKind::Recovered, [])));
    }

    public function testASiteWithoutGroupsIsHiddenFromAGroupRestrictedPuller(): void
    {
        self::assertFalse($this->puller(groups: ['prod'])->allowsEvent($this->event(EventKind::Down, [])));
    }

    public function testFindKeyAndScope(): void
    {
        $puller = $this->puller();

        self::assertNotNull($puller->findKey('k1'));
        self::assertNull($puller->findKey('other'));
        self::assertTrue($puller->hasScope(Puller::SCOPE_EVENTS_READ));
        self::assertFalse($puller->hasScope('report:read'));
    }

    public function testTheGroupFilterMatchesAnyOfTheSitesGroups(): void
    {
        $puller = $this->puller(groups: ['prod']);

        self::assertTrue($puller->allowsEvent($this->event(EventKind::Down, ['web', 'prod'])));
        self::assertFalse($puller->allowsEvent($this->event(EventKind::Down, ['staging'])));
    }

    public function testTheKindFilterLimitsWhichEventsAreVisible(): void
    {
        $puller = $this->puller(kinds: [EventKind::Down]);

        self::assertTrue($puller->allowsEvent($this->event(EventKind::Down, [])));
        self::assertFalse($puller->allowsEvent($this->event(EventKind::Recovered, [])));
    }

    /** @param string[] $groups */
    private function event(EventKind $kind, array $groups): NotificationEvent
    {
        return new NotificationEvent(1, $kind, 'a', 'A', $groups, new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, null, 'self');
    }

    private function key(bool $enabled, ?DateTimeImmutable $expiresAt): PullerKey
    {
        return new PullerKey('k1', str_repeat('0', 64), $enabled, new DateTimeImmutable('2026-01-01T00:00:00+00:00'), $expiresAt);
    }

    /**
     * @param string[] $groups
     * @param EventKind[] $kinds
     */
    private function puller(array $groups = [], array $kinds = []): Puller
    {
        return new Puller('p', 'P', true, [Puller::SCOPE_EVENTS_READ], $groups, $kinds, null, [$this->key(true, null)]);
    }
}
