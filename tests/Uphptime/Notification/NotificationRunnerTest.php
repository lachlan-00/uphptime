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

namespace Uphptime\Tests\Notification;

use PHPUnit\Framework\TestCase;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Notification\NotificationRunner;
use Uphptime\Scheduling\Lockfile;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;

final class NotificationRunnerTest extends TestCase
{
    private string $lockPath;

    public function testReleasesTheLockWhenTheDispatcherThrows(): void
    {
        $runner = new NotificationRunner(
            new NotificationDispatcher(new InMemoryEventRepository(), new \Uphptime\Tests\Storage\ThrowingDeliveryRepository(), new ChannelRegistry(['hook' => ['type' => 'fake']], [new FakeChannelFactory()]), new FakeClock()),
            new Lockfile($this->lockPath),
            20,
        );

        try {
            $runner->run();
            self::fail('Expected the dispatcher failure to propagate.');
        } catch (\RuntimeException) {
            self::assertNotNull($this->runner()->run(), 'the lock must not stay held');
        }
    }

    public function testReturnsNullWhenAnotherRunHoldsTheLock(): void
    {
        $holder = new Lockfile($this->lockPath);
        self::assertTrue($holder->acquire());

        self::assertNull($this->runner()->run());

        $holder->release();
    }

    public function testRunsTheDispatcherAndReleasesTheLock(): void
    {
        $runner = $this->runner();

        self::assertNotNull($runner->run());
        self::assertNotNull($runner->run(), 'the lock was released after the first run');
    }

    protected function setUp(): void
    {
        $this->lockPath = sys_get_temp_dir() . '/uphptime-notify-lock-' . bin2hex(random_bytes(4)) . '.lock';
    }

    protected function tearDown(): void
    {
        @unlink($this->lockPath);
    }

    private function runner(): NotificationRunner
    {
        $dispatcher = new NotificationDispatcher(new InMemoryEventRepository(), new InMemoryDeliveryRepository(), new ChannelRegistry([], []), new FakeClock());

        return new NotificationRunner($dispatcher, new Lockfile($this->lockPath), 20);
    }
}
