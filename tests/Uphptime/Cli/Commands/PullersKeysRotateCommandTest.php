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
use Uphptime\Cli\Commands\PullersKeysRotateCommand;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Puller\PullerToken;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryPullerRepository;
use Uphptime\Tests\Support\FakeClock;

final class PullersKeysRotateCommandTest extends TestCase
{
    /** @return array<string, array<int, string>> */
    public static function invalidInvocations(): array
    {
        return [
            'missing id' => [],
            'unknown puller' => ['--id=ghost'],
            'bad overlap' => ['--id=runbook', '--overlap-hours=soon'],
            'bad expiry' => ['--id=runbook', '--expires=never'],
        ];
    }

    public function testAddsANewKeyAndLetsTheOldOneExpireAfterTheOverlap(): void
    {
        $pullers = $this->seeded();
        $output  = new FakeConsoleOutput();

        $exitCode = (new PullersKeysRotateCommand($pullers, new FakeClock('2026-01-02T00:00:00+00:00'), $output))->run(['--id=runbook']);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        $parsed  = PullerToken::parse($printed['token']);
        self::assertNotNull($parsed);
        $puller = $pullers->find('runbook');
        self::assertNotNull($puller);
        self::assertCount(2, $puller->keys);
        self::assertSame('2026-01-03T00:00:00+00:00', $puller->findKey('old')?->expiresAt?->format(DATE_ATOM));
        self::assertSame('2026-01-03T00:00:00+00:00', $printed['old_keys_expire_at']);
        self::assertSame(PullerToken::hash($parsed['secret']), $puller->findKey($parsed['keyId'])?->secretHash);
        self::assertNull($puller->findKey($parsed['keyId'])?->expiresAt);
    }

    public function testAnOldKeyAlreadyExpiringSoonerKeepsItsOwnExpiry(): void
    {
        $pullers = new InMemoryPullerRepository();
        $soon    = new DateTimeImmutable('2026-01-02T06:00:00+00:00');
        $pullers->save(new Puller('runbook', 'Runbook', true, [Puller::SCOPE_EVENTS_READ], [], [], null, [new PullerKey('old', 'hash', true, new DateTimeImmutable('2026-01-01T00:00:00+00:00'), $soon)]));

        (new PullersKeysRotateCommand($pullers, new FakeClock('2026-01-02T00:00:00+00:00'), new FakeConsoleOutput()))->run(['--id=runbook']);

        self::assertEquals($soon, $pullers->find('runbook')?->findKey('old')?->expiresAt);
    }

    public function testAZeroOverlapCutsTheOldKeyOffImmediately(): void
    {
        $pullers = $this->seeded();
        $clock   = new FakeClock('2026-01-02T00:00:00+00:00');

        (new PullersKeysRotateCommand($pullers, $clock, new FakeConsoleOutput()))->run(['--id=runbook', '--overlap-hours=0']);

        self::assertFalse($pullers->find('runbook')?->findKey('old')?->isUsableAt($clock->now()));
    }

    /** @dataProvider invalidInvocations */
    public function testRejectsInvalidInput(string ...$arguments): void
    {
        $pullers = $this->seeded();

        $exitCode = (new PullersKeysRotateCommand($pullers, new FakeClock(), new FakeConsoleOutput()))->run($arguments);

        self::assertSame(1, $exitCode);
        self::assertCount(1, $pullers->find('runbook')->keys ?? []);
    }

    private function seeded(): InMemoryPullerRepository
    {
        $pullers = new InMemoryPullerRepository();
        $pullers->save(new Puller('runbook', 'Runbook', true, [Puller::SCOPE_EVENTS_READ], [], [], null, [new PullerKey('old', 'hash', true, new DateTimeImmutable('2026-01-01T00:00:00+00:00'))]));

        return $pullers;
    }
}
