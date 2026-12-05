<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright uPHPtime contributors, 2026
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

namespace Uphptime\Cli;

/**
 * One-line, human-readable blurbs for `help`, kept separate from the action map itself so
 * CliApplication's registered actions (the authoritative list) never have to carry display text.
 */
final class CommandDescriptions
{
    /** @return array<string, string> */
    public static function all(): array
    {
        return [
            'config:check' => 'Report any config/node.json key missing its value (pass --fix to add them with their defaults)',
            'sites:add' => 'Add a new site to monitor',
            'sites:list' => 'List sites and their current status',
            'sites:remove' => "Remove a site (pass --purge-history to also delete its history/rollups)",
            'maintenance:add' => 'Add a one-off maintenance window for a site',
            'maintenance:list' => "List a site's maintenance windows",
            'maintenance:remove' => "Remove one of a site's maintenance windows",
            'maintenance:schedule:add' => 'Add a recurring maintenance schedule to the catalog (hour/day/week/month), in its own timezone',
            'maintenance:schedule:list' => 'List the maintenance schedule catalog and which sites each one is assigned to',
            'maintenance:schedule:remove' => 'Remove a schedule from the catalog (and un-assign it from every site)',
            'maintenance:schedule:assign' => 'Assign an existing maintenance schedule to a site',
            'maintenance:schedule:unassign' => 'Un-assign a maintenance schedule from a site',
            'check:run' => 'Run one scheduled check pass (normally invoked by cron)',
            'check:recheck' => 'Recheck sites whose last check did not pass and restore any that recovered (run every minute by cron)',
            'report' => 'Print a day/month/overall uptime report for one site (--id=/--name=/positional) or a whole --group=',
            'report:key:rotate' => 'Set a new report API key and print it once (only its hash is kept); the old key works for --overlap-hours= (default 24)',
            'pinger:refresh-cache' => "Proactively refresh this node's delegated-check result cache",
            'peers:add' => 'Add a peer and its first key (admin-to-admin key exchange)',
            'peers:list' => 'List peers, their keys (never secrets) and current reputation',
            'peers:remove' => 'Remove a peer (pass --purge-reputation to also drop its scoring history)',
            'peers:set' => "Update an existing peer's settings without touching its keys",
            'peers:keys:add' => 'Add an additional key to an existing peer',
            'peers:keys:rotate' => "Rotate a peer's active outbound key, with no hard-cutover moment",
            'peers:keys:retire' => "Permanently remove one of a peer's keys (manual revocation)",
            'peers:allowlist:add' => 'Scope which targets a peer may be asked to probe',
            'peers:allowlist:remove' => "Remove one pattern from a peer's target allowlist",
            'peers:allowlist:clear' => "Clear a peer's entire target allowlist",
            'peers:reputation:reset' => "Reset a peer's local reputation back to neutral",
            'pullers:add' => 'Add a puller (a poller script or runbook) and print its key once; limit it with --groups= and --events=down,recovered',
            'pullers:list' => 'List pullers, their keys (never secrets) and when each last polled',
            'pullers:set' => "Update a puller's label, --enabled=, --groups=, --events= or --rate-limit= without touching its keys",
            'pullers:remove' => 'Remove a puller and every key it holds',
            'pullers:keys:rotate' => "Add a new key to a puller and let its old keys expire after --overlap-hours= (default 24)",
            'pullers:keys:retire' => "Remove one of a puller's keys outright (manual revocation)",
            'events:list' => 'Print confirmed down/recovered events after --after=ID as JSON (the local view of the feed API)',
            'notify:run' => 'Queue new events for the notification channels and send what is due (also run by check:run; schedule it every minute too)',
            'notify:list' => 'List the notification channels and their deliveries (--status=pending,failed,dead,sent --limit=)',
            'notify:test' => 'Send a test notification straight to a channel: notify:test NAME',
            'storage:install' => 'Create the MySQL or PostgreSQL schema and apply pending upgrades (idempotent)',
            'storage:check' => 'Check the MySQL or PostgreSQL schema version and that every table, column and index exists (read-only)',
            'storage:upgrade' => 'Upgrade the MySQL or PostgreSQL schema to the required version and install anything missing (required after updating)',
            'storage:export' => "Copy this node's full data to a JSON-layout directory",
            'storage:import' => "Restore this node's full data from a JSON-layout directory",
        ];
    }
}
