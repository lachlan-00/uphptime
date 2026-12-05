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
use Uphptime\Cli\Commands\NotifyListCommand;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\Delivery;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Notification\FakeChannelFactory;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;

final class NotifyListCommandTest extends TestCase
{
    /** @return array<string, array<int, string>> */
    public static function invalidOptions(): array
    {
        return [
            'unknown status' => ['--status=lost'],
            'zero limit' => ['--limit=0'],
            'text limit' => ['--limit=many'],
        ];
    }

    public function testListsChannelsWithoutTheirSettingsAndTheDeliveriesNotYetSent(): void
    {
        $deliveries = new InMemoryDeliveryRepository();
        $now        = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $deliveries->setCursor('hook', 7);
        $pending = $deliveries->enqueue(new Delivery(0, 5, 'hook', 'site-a', DeliveryStatus::Pending, 0, $now, null, $now));
        $sent    = $deliveries->enqueue(new Delivery(0, 6, 'hook', 'site-a', DeliveryStatus::Pending, 0, $now, null, $now));
        self::assertNotNull($pending);
        self::assertNotNull($sent);
        $deliveries->save($sent->sent($now));
        $output = new FakeConsoleOutput();

        $exitCode = $this->command($deliveries, $output)->run([]);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        self::assertSame([['name' => 'hook', 'type' => 'fake', 'enabled' => true, 'groups' => ['prod'], 'events' => ['down'], 'cursor' => 7]], $printed['channels']);
        self::assertStringNotContainsString('hook_secret', (string) $output->lastLine());
        self::assertSame([5], array_column($printed['deliveries'], 'event_id'));
        self::assertArrayHasKey('mystery', $printed['channel_errors']);
    }

    /** @dataProvider invalidOptions */
    public function testRejectsInvalidOptions(string $option): void
    {
        $output = new FakeConsoleOutput();

        self::assertSame(1, $this->command(new InMemoryDeliveryRepository(), $output)->run([$option]));
        self::assertNotNull($output->lastErrorLine());
    }

    public function testStatusAndLimitSelectWhatIsListed(): void
    {
        $deliveries = new InMemoryDeliveryRepository();
        $now        = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        foreach ([1, 2, 3] as $eventId) {
            $stored = $deliveries->enqueue(new Delivery(0, $eventId, 'hook', 'site-a', DeliveryStatus::Pending, 0, $now, null, $now));
            self::assertNotNull($stored);
            $deliveries->save($stored->sent($now));
        }

        $output = new FakeConsoleOutput();
        $this->command($deliveries, $output)->run(['--status=sent', '--limit=2']);

        self::assertSame([3, 2], array_column($output->lastLineDecoded()['deliveries'], 'event_id'));
    }

    private function command(InMemoryDeliveryRepository $deliveries, FakeConsoleOutput $output): NotifyListCommand
    {
        $registry = new ChannelRegistry([
            'hook' => ['type' => 'fake', 'groups' => ['prod'], 'events' => ['down'], 'secret' => 'hook_secret'],
            'mystery' => ['type' => 'carrier-pigeon'],
        ], [new FakeChannelFactory()]);

        return new NotifyListCommand($registry, $deliveries, $output);
    }
}
