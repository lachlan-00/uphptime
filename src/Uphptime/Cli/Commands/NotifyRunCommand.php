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
use Uphptime\Notification\DispatchSummary;
use Uphptime\Notification\NotificationRunner;

// Sends due deliveries (and queues new events first); failures are recorded on the deliveries and retried, so this exits 0 unless another run holds the lock (2).
final class NotifyRunCommand implements CommandInterface
{
    public function __construct(
        private readonly NotificationRunner $runner,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);
        $budget  = isset($options['budget']) && preg_match('/^\d{1,5}$/D', $options['budget']) === 1 ? (int) $options['budget'] : null;

        if (isset($options['budget']) && $budget === null) {
            $this->output->writeErrorLine(json_encode(['error' => '--budget must be a whole number of seconds.'], JSON_THROW_ON_ERROR));

            return 1;
        }

        $summary = $this->runner->run($budget);
        if (!$summary instanceof DispatchSummary) {
            $this->output->writeErrorLine(json_encode(['error' => 'Another notify:run is already in progress.'], JSON_THROW_ON_ERROR));

            return 2;
        }

        $this->output->writeLine(json_encode($summary->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }
}
