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

namespace Uphptime\Tests\Cli\Commands;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Cli\Commands\PullersListCommand;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryPullerRepository;
use Uphptime\Tests\Support\FakeClock;

final class PullersListCommandTest extends TestCase
{
    public function testListsPullersAndKeysWithoutAnySecretMaterial(): void
    {
        $pullers = new InMemoryPullerRepository();
        $created = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $pullers->save(new Puller('runbook', 'Runbook', true, [Puller::SCOPE_EVENTS_READ], ['prod'], [EventKind::Down], 30, [
            new PullerKey('live', 'secret-hash-live', true, $created),
            new PullerKey('old', 'secret-hash-old', true, $created, new DateTimeImmutable('2025-12-31T00:00:00+00:00')),
        ]));
        $pullers->recordSeen('runbook', 'live', new DateTimeImmutable('2026-01-01T12:00:00+00:00'), 7);
        $output = new FakeConsoleOutput();

        $exitCode = (new PullersListCommand($pullers, new FakeClock('2026-01-02T00:00:00+00:00'), $output))->run([]);

        self::assertSame(0, $exitCode);
        $rows = $output->lastLineDecoded();
        self::assertCount(1, $rows);
        self::assertSame(['prod'], $rows[0]['groups']);
        self::assertSame(['down'], $rows[0]['event_kinds']);
        self::assertSame(7, $rows[0]['last_cursor']);
        self::assertSame('live', $rows[0]['last_key_id']);
        self::assertSame([true, false], array_column($rows[0]['keys'], 'usable'));
        self::assertNotNull($rows[0]['keys'][0]['last_used_at']);
        self::assertStringNotContainsString('secret-hash', (string) $output->lastLine());
    }

    public function testNoPullersIsAnEmptyList(): void
    {
        $output = new FakeConsoleOutput();

        (new PullersListCommand(new InMemoryPullerRepository(), new FakeClock(), $output))->run([]);

        self::assertSame([], $output->lastLineDecoded());
    }
}
