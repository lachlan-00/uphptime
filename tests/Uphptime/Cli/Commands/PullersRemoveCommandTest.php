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
use Uphptime\Cli\Commands\PullersRemoveCommand;
use Uphptime\Puller\Puller;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryPullerRepository;

final class PullersRemoveCommandTest extends TestCase
{
    public function testAnUnknownOrMissingIdFails(): void
    {
        $command = new PullersRemoveCommand(new InMemoryPullerRepository(), new FakeConsoleOutput());

        self::assertSame(1, $command->run(['--id=ghost']));
        self::assertSame(1, $command->run([]));
    }

    public function testRemovesThePuller(): void
    {
        $pullers = new InMemoryPullerRepository();
        $pullers->save(new Puller('runbook', 'Runbook', true, [], [], [], null, []));

        $exitCode = (new PullersRemoveCommand($pullers, new FakeConsoleOutput()))->run(['--id=runbook']);

        self::assertSame(0, $exitCode);
        self::assertSame([], $pullers->all());
    }
}
