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
use Uphptime\Cli\Commands\NotifyRunCommand;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Notification\NotificationRunner;
use Uphptime\Scheduling\Lockfile;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Notification\FakeChannelFactory;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;

final class NotifyRunCommandTest extends TestCase
{
    private string $lockPath;

    public function testExitsTwoWhenAnotherRunHoldsTheLock(): void
    {
        $holder = new Lockfile($this->lockPath);
        self::assertTrue($holder->acquire());
        $output = new FakeConsoleOutput();

        $exitCode = (new NotifyRunCommand($this->runner(new InMemoryEventRepository(), new FakeChannelFactory()), $output))->run([]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('already in progress', (string) $output->lastErrorLine());

        $holder->release();
    }

    public function testQueuesAndSendsAndPrintsTheSummary(): void
    {
        $factory = new FakeChannelFactory();
        $events  = new InMemoryEventRepository();
        $output  = new FakeConsoleOutput();
        $command = new NotifyRunCommand($this->runner($events, $factory), $output);

        self::assertSame(0, $command->run([]));
        $events->append(new NotificationEvent(0, EventKind::Down, 'site-a', 'Site A', [], new \DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self'));

        self::assertSame(0, $command->run([]));

        $printed = $output->lastLineDecoded();
        self::assertSame(1, $printed['enqueued']);
        self::assertSame(1, $printed['sent']);
        self::assertSame(0, $printed['dead']);
        self::assertFalse($printed['budget_exhausted']);
        self::assertCount(1, $factory->channel('hook')->sent);
    }

    public function testRejectsABadBudget(): void
    {
        $output = new FakeConsoleOutput();

        $exitCode = (new NotifyRunCommand($this->runner(new InMemoryEventRepository(), new FakeChannelFactory()), $output))->run(['--budget=soon']);

        self::assertSame(1, $exitCode);
        self::assertNotNull($output->lastErrorLine());
    }

    protected function setUp(): void
    {
        $this->lockPath = sys_get_temp_dir() . '/uphptime-notify-cmd-lock-' . bin2hex(random_bytes(4)) . '.lock';
    }

    protected function tearDown(): void
    {
        @unlink($this->lockPath);
    }

    private function runner(InMemoryEventRepository $events, FakeChannelFactory $factory): NotificationRunner
    {
        $dispatcher = new NotificationDispatcher($events, new InMemoryDeliveryRepository(), new ChannelRegistry(['hook' => ['type' => 'fake']], [$factory]), new FakeClock());

        return new NotificationRunner($dispatcher, new Lockfile($this->lockPath), 20);
    }
}
