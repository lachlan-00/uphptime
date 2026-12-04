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
use Uphptime\Notification\NotificationEvent;
use Uphptime\Storage\EventRepositoryInterface;

// Prints confirmed events after a cursor as JSON, the local equivalent of the feed API but unfiltered.
final class EventsListCommand implements CommandInterface
{
    private const DEFAULT_LIMIT = 100;

    private const MAX_LIMIT = 500;

    public function __construct(
        private readonly EventRepositoryInterface $eventRepository,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);
        $after   = $options['after'] ?? '0';
        $limit   = $options['limit'] ?? (string) self::DEFAULT_LIMIT;

        if (preg_match('/^\d{1,18}$/D', $after) !== 1 || preg_match('/^[1-9]\d{0,3}$/D', $limit) !== 1) {
            $this->output->writeErrorLine(json_encode(['error' => 'The --after and --limit options must be whole numbers, and --limit at least 1.'], JSON_THROW_ON_ERROR));

            return 1;
        }

        $events = $this->eventRepository->after((int) $after, min((int) $limit, self::MAX_LIMIT));

        $this->output->writeLine(json_encode([
            'latest_id' => $this->eventRepository->latestId(),
            'events' => array_map(static fn(NotificationEvent $event): array => $event->toArray(), $events),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }
}
