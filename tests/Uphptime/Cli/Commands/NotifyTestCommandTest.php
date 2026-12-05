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
use Uphptime\Cli\Commands\NotifyTestCommand;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Notification\FakeChannelFactory;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;

final class NotifyTestCommandTest extends TestCase
{
    public function testNeedsAChannelName(): void
    {
        $output = new FakeConsoleOutput();

        self::assertSame(1, $this->command(new FakeChannelFactory(), $output)->run(['--verbose']));
        self::assertNotNull($output->lastErrorLine());
    }

    public function testReportsAChannelThatFails(): void
    {
        $factory = new FakeChannelFactory();
        $factory->channel('hook')->failNext(new DeliveryFailedException('http_503'));
        $output = new FakeConsoleOutput();

        $exitCode = $this->command($factory, $output)->run(['hook']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('http_503', (string) $output->lastErrorLine());
    }

    public function testReportsAnUnknownChannel(): void
    {
        $output = new FakeConsoleOutput();

        self::assertSame(1, $this->command(new FakeChannelFactory(), $output)->run(['ghost']));
        self::assertStringContainsString('ghost', (string) $output->lastErrorLine());
    }

    public function testSendsATestNotificationToTheNamedChannel(): void
    {
        $factory = new FakeChannelFactory();
        $output  = new FakeConsoleOutput();

        $exitCode = $this->command($factory, $output)->run(['hook']);

        self::assertSame(0, $exitCode);
        self::assertSame(['channel' => 'hook', 'status' => 'sent'], $output->lastLineDecoded());
        self::assertSame('notify:test', $factory->channel('hook')->sent[0]->source);
    }

    private function command(FakeChannelFactory $factory, FakeConsoleOutput $output): NotifyTestCommand
    {
        $dispatcher = new NotificationDispatcher(new InMemoryEventRepository(), new InMemoryDeliveryRepository(), new ChannelRegistry(['hook' => ['type' => 'fake']], [$factory]), new FakeClock());

        return new NotifyTestCommand($dispatcher, $output);
    }
}
