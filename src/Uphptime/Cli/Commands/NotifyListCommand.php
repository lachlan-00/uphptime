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

namespace Uphptime\Cli\Commands;

use Uphptime\Cli\ArgvOptions;
use Uphptime\Cli\CommandInterface;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\Delivery;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Notification\EventKind;
use Uphptime\Storage\DeliveryRepositoryInterface;

// Prints the configured channels (settings are never shown) and the newest deliveries; by default only those not yet sent, --status=sent,pending,failed,dead picks others.
final class NotifyListCommand implements CommandInterface
{
    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 500;

    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly DeliveryRepositoryInterface $deliveries,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options  = ArgvOptions::parse($args);
        $limit    = $options['limit'] ?? (string) self::DEFAULT_LIMIT;
        $statuses = $this->statuses($options['status'] ?? 'pending,failed,dead');

        if (preg_match('/^[1-9]\d{0,3}$/D', $limit) !== 1 || $statuses === null) {
            $this->output->writeErrorLine(json_encode(['error' => 'The --limit option must be a whole number of at least 1, and --status a comma-separated list of pending, failed, sent, dead or suppressed.'], JSON_THROW_ON_ERROR));

            return 1;
        }

        $channels = [];
        foreach ($this->channels->configs() as $name => $config) {
            $channels[] = [
                'name' => $name,
                'type' => $config->type,
                'enabled' => $config->enabled,
                'groups' => $config->groups,
                'events' => array_map(static fn(EventKind $kind): string => $kind->value, $config->eventKinds),
                'cursor' => $this->deliveries->cursor($name),
            ];
        }

        $this->output->writeLine(json_encode([
            'channels' => $channels,
            'channel_errors' => (object) $this->channels->errors(),
            'deliveries' => array_map(static fn(Delivery $delivery): array => $delivery->toArray(), $this->deliveries->recent($statuses, min((int) $limit, self::MAX_LIMIT))),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }

    /** @return DeliveryStatus[]|null null when a name is not a status */
    private function statuses(string $value): ?array
    {
        $statuses = [];

        foreach (explode(',', $value) as $name) {
            $status = DeliveryStatus::tryFrom(trim($name));
            if (!$status instanceof DeliveryStatus) {
                return null;
            }

            $statuses[] = $status;
        }

        return $statuses;
    }
}
