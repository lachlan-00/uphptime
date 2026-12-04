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

use PHPUnit\Framework\TestCase;
use Uphptime\Cli\Commands\PullersAddCommand;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerToken;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryPullerRepository;
use Uphptime\Tests\Support\FakeClock;

final class PullersAddCommandTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function invalidInvocations(): array
    {
        return [
            'unknown event' => ['--events=exploded'],
            'bad rate limit' => ['--rate-limit=0'],
            'bad expiry' => ['--expires=not-a-date'],
        ];
    }

    public function testAddsAPullerAndPrintsATokenWhoseHashIsStored(): void
    {
        $pullers = new InMemoryPullerRepository();
        $output  = new FakeConsoleOutput();

        $exitCode = (new PullersAddCommand($pullers, new FakeClock(), $output))->run(['--id=runbook', '--label=Azure runbook']);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        $parsed  = PullerToken::parse($printed['token']);
        self::assertNotNull($parsed);
        self::assertSame($parsed['keyId'], $printed['key_id']);

        $puller = $pullers->find('runbook');
        self::assertNotNull($puller);
        self::assertTrue($puller->enabled);
        self::assertSame([Puller::SCOPE_EVENTS_READ], $puller->scopes);
        self::assertCount(1, $puller->keys);
        self::assertSame(PullerToken::hash($parsed['secret']), $puller->keys[0]->secretHash);
        self::assertNotSame($parsed['secret'], $puller->keys[0]->secretHash);
    }

    public function testRejectsABadIdAMissingLabelAndADuplicate(): void
    {
        $pullers = new InMemoryPullerRepository();
        $command = new PullersAddCommand($pullers, new FakeClock(), new FakeConsoleOutput());

        self::assertSame(1, $command->run(['--id=has space', '--label=L']));
        self::assertSame(1, $command->run(['--id=ok']));
        self::assertSame(0, $command->run(['--id=ok', '--label=L']));
        self::assertSame(1, $command->run(['--id=ok', '--label=Again']));
        self::assertCount(1, $pullers->all());
    }

    /** @dataProvider invalidInvocations */
    public function testRejectsInvalidInput(string $argument): void
    {
        $pullers = new InMemoryPullerRepository();
        $output  = new FakeConsoleOutput();

        $exitCode = (new PullersAddCommand($pullers, new FakeClock(), $output))->run(['--id=ok', '--label=L', $argument]);

        self::assertSame(1, $exitCode);
        self::assertSame([], $pullers->all());
        self::assertNotNull($output->lastErrorLine());
    }

    public function testStoresFiltersRateLimitAndExpiry(): void
    {
        $pullers = new InMemoryPullerRepository();

        $exitCode = (new PullersAddCommand($pullers, new FakeClock(), new FakeConsoleOutput()))->run([
            '--id=runbook', '--label=R', '--groups=prod, web', '--events=down', '--rate-limit=30', '--expires=2027-01-01T00:00:00+00:00',
        ]);

        self::assertSame(0, $exitCode);
        $puller = $pullers->find('runbook');
        self::assertNotNull($puller);
        self::assertSame(['prod', 'web'], $puller->groups);
        self::assertSame([EventKind::Down], $puller->eventKinds);
        self::assertSame(30, $puller->rateLimitPerMinute);
        self::assertSame('2027-01-01T00:00:00+00:00', $puller->keys[0]->expiresAt?->format(DATE_ATOM));
    }
}
