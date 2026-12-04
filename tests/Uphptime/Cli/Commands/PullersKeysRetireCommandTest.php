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
use Uphptime\Cli\Commands\PullersKeysRetireCommand;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryPullerRepository;

final class PullersKeysRetireCommandTest extends TestCase
{
    /** @return array<string, array<int, string>> */
    public static function invalidInvocations(): array
    {
        return [
            'missing key id' => ['--id=runbook'],
            'unknown puller' => ['--id=ghost', '--key-id=old'],
            'unknown key' => ['--id=runbook', '--key-id=nope'],
        ];
    }

    /** @dataProvider invalidInvocations */
    public function testRejectsInvalidInput(string ...$arguments): void
    {
        $pullers = $this->seeded();

        self::assertSame(1, (new PullersKeysRetireCommand($pullers, new FakeConsoleOutput()))->run($arguments));
        self::assertCount(2, $pullers->find('runbook')->keys ?? []);
    }

    public function testRemovesOnlyTheNamedKey(): void
    {
        $pullers = $this->seeded();
        $output  = new FakeConsoleOutput();

        $exitCode = (new PullersKeysRetireCommand($pullers, $output))->run(['--id=runbook', '--key-id=old']);

        self::assertSame(0, $exitCode);
        self::assertNull($pullers->find('runbook')?->findKey('old'));
        self::assertNotNull($pullers->find('runbook')?->findKey('new'));
        self::assertSame(1, $output->lastLineDecoded()['remaining_keys']);
    }

    private function seeded(): InMemoryPullerRepository
    {
        $pullers = new InMemoryPullerRepository();
        $created = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $pullers->save(new Puller('runbook', 'Runbook', true, [Puller::SCOPE_EVENTS_READ], [], [], null, [new PullerKey('old', 'h1', true, $created), new PullerKey('new', 'h2', true, $created)]));

        return $pullers;
    }
}
