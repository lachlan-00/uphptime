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
use Uphptime\Check\CheckResult;
use Uphptime\Check\CheckRunner;
use Uphptime\Cli\Commands\CheckRunCommand;
use Uphptime\Config\Config;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Notification\NotificationRunner;
use Uphptime\Reporting\RetentionPruner;
use Uphptime\Reporting\RollupBuilder;
use Uphptime\Scheduling\Lockfile;
use Uphptime\Site\CheckType;
use Uphptime\Site\Site;
use Uphptime\Site\SiteRuntimeState;
use Uphptime\Site\SiteState;
use Uphptime\Site\SiteStateMachine;
use Uphptime\Storage\DeliveryRepositoryInterface;
use Uphptime\Tests\Api\ChallengeToken\InMemoryChallengeTokenStore;
use Uphptime\Tests\Check\FakeChecker;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Notification\FakeChannelFactory;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Storage\InMemoryHistoryRepository;
use Uphptime\Tests\Storage\InMemoryMaintenanceScheduleRepository;
use Uphptime\Tests\Storage\InMemoryRollupRepository;
use Uphptime\Tests\Storage\InMemorySiteRepository;
use Uphptime\Tests\Storage\ThrowingDeliveryRepository;
use Uphptime\Tests\Support\FakeClock;

// The promise that matters: whatever notifications do, check:run still checks, saves and exits 0.
final class CheckRunCommandNotificationsTest extends TestCase
{
    private string $directory;

    public function testAFailingNotificationStoreNeverStopsCheckRun(): void
    {
        $output = new FakeConsoleOutput();

        $exitCode = $this->command(new ThrowingDeliveryRepository(), $output)->run([]);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        self::assertSame(1, $printed['checked']);
        self::assertStringContainsString('deliveries store is down', $printed['notifications']['error']);
    }

    public function testASkippedNotificationRunIsReportedNotFailed(): void
    {
        $holder = new Lockfile($this->directory . '/notify.lock');
        self::assertTrue($holder->acquire());
        $output = new FakeConsoleOutput();

        $exitCode = $this->command(new InMemoryDeliveryRepository(), $output)->run([]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('already in progress', $output->lastLineDecoded()['notifications']['skipped']);

        $holder->release();
    }

    public function testReportsTheNotificationSummaryAfterTheChecks(): void
    {
        $output = new FakeConsoleOutput();

        $exitCode = $this->command(new InMemoryDeliveryRepository(), $output)->run([]);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        self::assertSame(1, $printed['checked']);
        self::assertSame(0, $printed['notifications']['sent']);
        self::assertArrayHasKey('enqueued', $printed['notifications']);
    }

    public function testTheCheckLockIsFreeWhileANotificationIsBeingSent(): void
    {
        $deliveries = new InMemoryDeliveryRepository();
        $deliveries->setCursor('hook', 0);
        $events = new InMemoryEventRepository();
        $events->append(new NotificationEvent(0, EventKind::Down, 'site-a', 'Site A', [], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self'));
        $factory = new FakeChannelFactory();
        $free    = null;
        $factory->channel('hook')->onSend(function () use (&$free): void {
            $probe = new Lockfile($this->directory . '/run.lock');
            $free  = $probe->acquire();
            $probe->release();
        });

        $output = new FakeConsoleOutput();
        $this->command($deliveries, $output, $events, $factory)->run([]);

        self::assertSame(1, $output->lastLineDecoded()['notifications']['sent']);
        self::assertTrue($free, 'a slow channel must not hold the check lock');
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-checkrun-notify-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function command(DeliveryRepositoryInterface $deliveries, FakeConsoleOutput $output, ?InMemoryEventRepository $events = null, ?FakeChannelFactory $factory = null): CheckRunCommand
    {
        $sites = new InMemorySiteRepository();
        $sites->save($this->dueSite());
        $history = new InMemoryHistoryRepository();
        $rollups = new InMemoryRollupRepository();
        $clock   = new FakeClock();
        $runner  = new CheckRunner(
            $sites,
            $history,
            new InMemoryMaintenanceScheduleRepository(),
            new SiteStateMachine(),
            new RollupBuilder($sites, $history, $rollups, $clock),
            new RetentionPruner($sites, $history, $rollups, $clock),
            $clock,
            new Config('data', 300, 90, 10, 240, 900, 'uphptime-test', 'UTC'),
            new InMemoryChallengeTokenStore(),
            new FakeChecker([CheckResult::pass()]),
            new FakeChecker(),
            new FakeChecker(),
            new FakeChecker(),
        );

        $dispatcher = new NotificationDispatcher($events ?? new InMemoryEventRepository(), $deliveries, new ChannelRegistry(['hook' => ['type' => 'fake']], [$factory ?? new FakeChannelFactory()]), $clock);

        return new CheckRunCommand(
            $runner,
            new Lockfile($this->directory . '/run.lock'),
            $output,
            0,
            null,
            new NotificationRunner($dispatcher, new Lockfile($this->directory . '/notify.lock'), 20),
        );
    }

    private function dueSite(): Site
    {
        $nextDueAt = new DateTimeImmutable('2025-01-01T00:00:00+00:00');

        return new Site('a', 'a', 'https://example.test/', null, null, CheckType::Http, null, null, null, true, $nextDueAt, new SiteRuntimeState(SiteState::Unknown, 0, null, null, $nextDueAt, null));
    }
}
