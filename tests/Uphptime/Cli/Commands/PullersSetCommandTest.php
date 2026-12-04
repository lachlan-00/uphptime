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
use Uphptime\Cli\Commands\PullersSetCommand;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryPullerRepository;

final class PullersSetCommandTest extends TestCase
{
    /** @return array<string, array<int, string>> */
    public static function invalidInvocations(): array
    {
        return [
            'missing id' => ['--label=X'],
            'unknown puller' => ['--id=ghost', '--label=X'],
            'bad flag' => ['--id=runbook', '--label=X', '--enabled=maybe'],
            'bad event' => ['--id=runbook', '--label=X', '--events=sideways'],
        ];
    }

    public function testAnEmptyValueClearsAFilterOrTheRateLimit(): void
    {
        $pullers = $this->seeded();

        (new PullersSetCommand($pullers, new FakeConsoleOutput()))->run(['--id=runbook', '--groups=', '--events=', '--rate-limit=']);

        $puller = $pullers->find('runbook');
        self::assertNotNull($puller);
        self::assertSame([], $puller->groups);
        self::assertSame([], $puller->eventKinds);
        self::assertNull($puller->rateLimitPerMinute);
    }

    public function testChangesOnlyTheGivenSettingsAndKeepsKeys(): void
    {
        $pullers = $this->seeded();

        $exitCode = (new PullersSetCommand($pullers, new FakeConsoleOutput()))->run(['--id=runbook', '--label=Renamed', '--enabled=0', '--groups=web']);

        self::assertSame(0, $exitCode);
        $puller = $pullers->find('runbook');
        self::assertNotNull($puller);
        self::assertSame('Renamed', $puller->label);
        self::assertFalse($puller->enabled);
        self::assertSame(['web'], $puller->groups);
        self::assertSame([EventKind::Down], $puller->eventKinds);
        self::assertSame(30, $puller->rateLimitPerMinute);
        self::assertCount(1, $puller->keys);
    }

    /** @dataProvider invalidInvocations */
    public function testRejectsInvalidInputWithoutChangingAnything(string ...$arguments): void
    {
        $pullers = $this->seeded();

        $exitCode = (new PullersSetCommand($pullers, new FakeConsoleOutput()))->run($arguments);

        self::assertSame(1, $exitCode);
        self::assertSame('Runbook', $pullers->find('runbook')?->label);
    }

    private function seeded(): InMemoryPullerRepository
    {
        $pullers = new InMemoryPullerRepository();
        $pullers->save(new Puller('runbook', 'Runbook', true, [Puller::SCOPE_EVENTS_READ], ['prod'], [EventKind::Down], 30, [new PullerKey('k1', 'hash', true, new DateTimeImmutable('2026-01-01T00:00:00+00:00'))]));

        return $pullers;
    }
}
