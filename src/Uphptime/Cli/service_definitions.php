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

use function DI\autowire;
use function DI\factory;

use Psr\Container\ContainerInterface;
use Uphptime\Check\CheckRunner;
use Uphptime\Check\SiteRechecker;
use Uphptime\Cli\CliApplication;
use Uphptime\Cli\Commands\CheckRecheckCommand;
use Uphptime\Cli\Commands\CheckRunCommand;
use Uphptime\Cli\Commands\ConfigCheckCommand;
use Uphptime\Cli\Commands\EventsListCommand;
use Uphptime\Cli\Commands\MaintenanceAddCommand;
use Uphptime\Cli\Commands\MaintenanceListCommand;
use Uphptime\Cli\Commands\MaintenanceRemoveCommand;
use Uphptime\Cli\Commands\MaintenanceScheduleAddCommand;
use Uphptime\Cli\Commands\MaintenanceScheduleAssignCommand;
use Uphptime\Cli\Commands\MaintenanceScheduleListCommand;
use Uphptime\Cli\Commands\MaintenanceScheduleRemoveCommand;
use Uphptime\Cli\Commands\MaintenanceScheduleUnassignCommand;
use Uphptime\Cli\Commands\NotifyListCommand;
use Uphptime\Cli\Commands\NotifyRunCommand;
use Uphptime\Cli\Commands\NotifyTestCommand;
use Uphptime\Cli\Commands\PeersAddCommand;
use Uphptime\Cli\Commands\PeersAllowlistAddCommand;
use Uphptime\Cli\Commands\PeersAllowlistClearCommand;
use Uphptime\Cli\Commands\PeersAllowlistRemoveCommand;
use Uphptime\Cli\Commands\PeersKeysAddCommand;
use Uphptime\Cli\Commands\PeersKeysRetireCommand;
use Uphptime\Cli\Commands\PeersKeysRotateCommand;
use Uphptime\Cli\Commands\PeersListCommand;
use Uphptime\Cli\Commands\PeersRemoveCommand;
use Uphptime\Cli\Commands\PeersReputationResetCommand;
use Uphptime\Cli\Commands\PeersSetCommand;
use Uphptime\Cli\Commands\PingerRefreshCacheCommand;
use Uphptime\Cli\Commands\PullersAddCommand;
use Uphptime\Cli\Commands\PullersKeysRetireCommand;
use Uphptime\Cli\Commands\PullersKeysRotateCommand;
use Uphptime\Cli\Commands\PullersListCommand;
use Uphptime\Cli\Commands\PullersRemoveCommand;
use Uphptime\Cli\Commands\PullersSetCommand;
use Uphptime\Cli\Commands\ReportCommand;
use Uphptime\Cli\Commands\ReportKeyRotateCommand;
use Uphptime\Cli\Commands\SitesAddCommand;
use Uphptime\Cli\Commands\SitesListCommand;
use Uphptime\Cli\Commands\SitesRemoveCommand;
use Uphptime\Cli\Commands\StorageCheckCommand;
use Uphptime\Cli\Commands\StorageExportCommand;
use Uphptime\Cli\Commands\StorageImportCommand;
use Uphptime\Cli\Commands\StorageInstallCommand;
use Uphptime\Cli\Commands\StorageMigrateTimezoneCommand;
use Uphptime\Cli\Commands\StorageUpgradeCommand;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Cli\PeerKeyOptionResolver;
use Uphptime\Cli\StreamConsoleOutput;
use Uphptime\Config\Config;
use Uphptime\Notification\NotificationRunner;
use Uphptime\Pinger\CacheRefreshRunner;
use Uphptime\Scheduling\Lockfile;
use Uphptime\Site\NodeSiteSynchronizer;
use Uphptime\Storage\Pdo\SchemaGuard;
use Uphptime\Storage\PeerRepositoryInterface;
use Uphptime\Storage\Portability\StorageCopier;
use Uphptime\Storage\Portability\StorageWiper;
use Uphptime\Storage\SiteRepositoryInterface;
use Uphptime\Support\AtomicWriter;
use Uphptime\Support\ClockInterface;

return [
    CheckRunCommand::class => factory(static fn(ContainerInterface $c): CheckRunCommand => new CheckRunCommand(
        $c->get(CheckRunner::class),
        new Lockfile($c->get('data.dir') . '/run.lock'),
        $c->get(ConsoleOutputInterface::class),
        CheckRecheckCommand::MAX_HOLD_SECONDS + 10,
        $c->get(NodeSiteSynchronizer::class),
        $c->get(NotificationRunner::class),
    )),
    CheckRecheckCommand::class => factory(static fn(ContainerInterface $c): CheckRecheckCommand => new CheckRecheckCommand(
        $c->get(SiteRechecker::class),
        new Lockfile($c->get('data.dir') . '/run.lock'),
        $c->get(ConsoleOutputInterface::class),
    )),
    NodeSiteSynchronizer::class => factory(static fn(ContainerInterface $c): NodeSiteSynchronizer => new NodeSiteSynchronizer(
        $c->get(SiteRepositoryInterface::class),
        $c->get(PeerRepositoryInterface::class),
        $c->get(ClockInterface::class),
        $c->get(Config::class),
    )),
    CliApplication::class => factory(static fn(ContainerInterface $c): CliApplication => new CliApplication([
        'config:check' => $c->get(ConfigCheckCommand::class),
        'sites:add' => $c->get(SitesAddCommand::class),
        'sites:list' => $c->get(SitesListCommand::class),
        'sites:remove' => $c->get(SitesRemoveCommand::class),
        'maintenance:add' => $c->get(MaintenanceAddCommand::class),
        'maintenance:list' => $c->get(MaintenanceListCommand::class),
        'maintenance:remove' => $c->get(MaintenanceRemoveCommand::class),
        'maintenance:schedule:add' => $c->get(MaintenanceScheduleAddCommand::class),
        'maintenance:schedule:list' => $c->get(MaintenanceScheduleListCommand::class),
        'maintenance:schedule:remove' => $c->get(MaintenanceScheduleRemoveCommand::class),
        'maintenance:schedule:assign' => $c->get(MaintenanceScheduleAssignCommand::class),
        'maintenance:schedule:unassign' => $c->get(MaintenanceScheduleUnassignCommand::class),
        'check:run' => $c->get(CheckRunCommand::class),
        'check:recheck' => $c->get(CheckRecheckCommand::class),
        'report' => $c->get(ReportCommand::class),
        'report:key:rotate' => $c->get(ReportKeyRotateCommand::class),
        'pinger:refresh-cache' => $c->get(PingerRefreshCacheCommand::class),
        'peers:add' => $c->get(PeersAddCommand::class),
        'peers:list' => $c->get(PeersListCommand::class),
        'peers:remove' => $c->get(PeersRemoveCommand::class),
        'peers:set' => $c->get(PeersSetCommand::class),
        'peers:keys:add' => $c->get(PeersKeysAddCommand::class),
        'peers:keys:rotate' => $c->get(PeersKeysRotateCommand::class),
        'peers:keys:retire' => $c->get(PeersKeysRetireCommand::class),
        'peers:allowlist:add' => $c->get(PeersAllowlistAddCommand::class),
        'peers:allowlist:remove' => $c->get(PeersAllowlistRemoveCommand::class),
        'peers:allowlist:clear' => $c->get(PeersAllowlistClearCommand::class),
        'peers:reputation:reset' => $c->get(PeersReputationResetCommand::class),
        'pullers:add' => $c->get(PullersAddCommand::class),
        'pullers:list' => $c->get(PullersListCommand::class),
        'pullers:set' => $c->get(PullersSetCommand::class),
        'pullers:remove' => $c->get(PullersRemoveCommand::class),
        'pullers:keys:rotate' => $c->get(PullersKeysRotateCommand::class),
        'pullers:keys:retire' => $c->get(PullersKeysRetireCommand::class),
        'events:list' => $c->get(EventsListCommand::class),
        'notify:run' => $c->get(NotifyRunCommand::class),
        'notify:list' => $c->get(NotifyListCommand::class),
        'notify:test' => $c->get(NotifyTestCommand::class),
        'storage:install' => $c->get(StorageInstallCommand::class),
        'storage:upgrade' => $c->get(StorageUpgradeCommand::class),
        'storage:check' => $c->get(StorageCheckCommand::class),
        'storage:export' => $c->get(StorageExportCommand::class),
        'storage:import' => $c->get(StorageImportCommand::class),
        'storage:migrate-timezone' => $c->get(StorageMigrateTimezoneCommand::class),
    ], $c->get(ConsoleOutputInterface::class), static fn() => $c->get(SchemaGuard::class)->assertCurrent())),
    ConfigCheckCommand::class => factory(static fn(ContainerInterface $c): ConfigCheckCommand => new ConfigCheckCommand(
        $c->get('config.path'),
        $c->get(AtomicWriter::class),
        $c->get(ConsoleOutputInterface::class),
    )),
    ConsoleOutputInterface::class => factory(static fn(): ConsoleOutputInterface => new StreamConsoleOutput(STDOUT, STDERR)),
    EventsListCommand::class => autowire(),
    MaintenanceAddCommand::class => autowire(),
    MaintenanceListCommand::class => autowire(),
    MaintenanceRemoveCommand::class => autowire(),
    MaintenanceScheduleAddCommand::class => autowire(),
    MaintenanceScheduleAssignCommand::class => autowire(),
    MaintenanceScheduleListCommand::class => autowire(),
    MaintenanceScheduleRemoveCommand::class => autowire(),
    MaintenanceScheduleUnassignCommand::class => autowire(),
    NotifyListCommand::class => autowire(),
    NotifyRunCommand::class => autowire(),
    NotifyTestCommand::class => autowire(),
    PeerKeyOptionResolver::class => autowire(),
    PeersAddCommand::class => autowire(),
    PeersAllowlistAddCommand::class => autowire(),
    PeersAllowlistClearCommand::class => autowire(),
    PeersAllowlistRemoveCommand::class => autowire(),
    PeersKeysAddCommand::class => autowire(),
    PeersKeysRetireCommand::class => autowire(),
    PeersKeysRotateCommand::class => autowire(),
    PeersListCommand::class => autowire(),
    PeersRemoveCommand::class => autowire(),
    PeersReputationResetCommand::class => autowire(),
    PeersSetCommand::class => autowire(),
    PingerRefreshCacheCommand::class => factory(static fn(ContainerInterface $c): PingerRefreshCacheCommand => new PingerRefreshCacheCommand(
        $c->get(CacheRefreshRunner::class),
        new Lockfile($c->get('data.dir') . '/pinger_refresh.lock'),
        $c->get(ConsoleOutputInterface::class),
    )),
    PullersAddCommand::class => autowire(),
    PullersKeysRetireCommand::class => autowire(),
    PullersKeysRotateCommand::class => autowire(),
    PullersListCommand::class => autowire(),
    PullersRemoveCommand::class => autowire(),
    PullersSetCommand::class => autowire(),
    ReportCommand::class => autowire(),
    ReportKeyRotateCommand::class => autowire(),
    SitesAddCommand::class => autowire(),
    SitesListCommand::class => autowire(),
    SitesRemoveCommand::class => autowire(),
    StorageCopier::class => autowire(),
    StorageExportCommand::class => autowire(),
    StorageImportCommand::class => autowire(),
    StorageInstallCommand::class => autowire(),
    StorageMigrateTimezoneCommand::class => autowire(),
    StorageUpgradeCommand::class => autowire(),
    StorageCheckCommand::class => autowire(),
    StorageWiper::class => autowire(),
];
