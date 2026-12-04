<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright uPHPtime contributors, 2026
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

namespace Uphptime\Tests\Peer;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Config\Config;
use Uphptime\Peer\Peer;
use Uphptime\Peer\PeerActivityRecorder;
use Uphptime\Site\CheckType;
use Uphptime\Site\Site;
use Uphptime\Site\SiteRuntimeState;
use Uphptime\Site\SiteState;
use Uphptime\Site\SiteStateMachine;
use Uphptime\Tests\Storage\InMemoryHistoryRepository;
use Uphptime\Tests\Storage\InMemoryMaintenanceScheduleRepository;
use Uphptime\Tests\Storage\InMemorySiteRepository;
use Uphptime\Tests\Support\FakeClock;

final class PeerActivityRecorderTest extends TestCase
{
    public function testAnInboundRequestRecordsAPassAndDefersTheNextActiveCheck(): void
    {
        [$recorder, $sites, $history] = $this->build('2026-01-01T00:05:00+00:00', 'node-b');

        $recorder->record($this->peer('b'));

        $site = $sites->find('node-b');
        self::assertSame(SiteState::Up, $site?->state->status);
        self::assertEquals(new DateTimeImmutable('2026-01-01T00:10:00+00:00'), $site?->state->nextDueAt);
        $records = $history->readDay('node-b', '2026-01-01');
        self::assertCount(1, $records);
        self::assertSame(PeerActivityRecorder::SOURCE, $records[0]->source);
    }

    public function testAPeerWithoutAManagedNodeSiteIsIgnored(): void
    {
        [$recorder, , $history] = $this->build('2026-01-01T00:05:00+00:00', 'node-other');

        $recorder->record($this->peer('b'));

        self::assertSame([], $history->readDay('node-b', '2026-01-01'));
    }

    public function testASecondRequestInTheSameIntervalRecordsNothing(): void
    {
        [$recorder, , $history] = $this->build('2026-01-01T00:05:00+00:00', 'node-b');

        $recorder->record($this->peer('b'));
        $recorder->record($this->peer('b'));

        self::assertCount(1, $history->readDay('node-b', '2026-01-01'));
    }

    /** @return array{PeerActivityRecorder, InMemorySiteRepository, InMemoryHistoryRepository} */
    private function build(string $now, string $siteId): array
    {
        $due   = new DateTimeImmutable($now);
        $sites = new InMemorySiteRepository();
        $sites->save(new Site($siteId, $siteId, 'https://b.test/', null, null, CheckType::Http, null, null, null, true, $due->modify('-1 day'), new SiteRuntimeState(SiteState::Unknown, 0, null, null, $due, null)));

        $history = new InMemoryHistoryRepository();

        return [
            new PeerActivityRecorder($sites, $history, new InMemoryMaintenanceScheduleRepository(), new SiteStateMachine(), new FakeClock($now), new Config('data', 300, 90, 10, 240, 900, 'uphptime-test', 'UTC')),
            $sites,
            $history,
        ];
    }

    private function peer(string $id): Peer
    {
        return new Peer($id, $id, 'https://' . $id . '.test/', true, true, null, [], []);
    }
}
