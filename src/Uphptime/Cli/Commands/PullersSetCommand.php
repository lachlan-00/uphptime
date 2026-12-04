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

use InvalidArgumentException;
use Uphptime\Cli\ArgvOptions;
use Uphptime\Cli\CommandInterface;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Cli\PullerOptions;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Storage\PullerRepositoryInterface;

// Changes a puller's label, enabled flag, filters or rate limit without touching its keys; an empty --groups, --events or --rate-limit clears it.
final class PullersSetCommand implements CommandInterface
{
    public function __construct(
        private readonly PullerRepositoryInterface $pullerRepository,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);

        try {
            if (!isset($options['id'])) {
                throw new InvalidArgumentException('Missing required --id option.');
            }

            $puller = $this->pullerRepository->find($options['id']);
            if (!$puller instanceof Puller) {
                throw new InvalidArgumentException(sprintf('No puller with id "%s".', $options['id']));
            }

            $updated = $puller->withSettings(
                $options['label'] ?? $puller->label,
                isset($options['enabled']) ? $this->flag($options['enabled']) : $puller->enabled,
                isset($options['groups']) ? PullerOptions::csv($options['groups']) : $puller->groups,
                isset($options['events']) ? PullerOptions::eventKinds($options['events']) : $puller->eventKinds,
                isset($options['rate-limit']) ? ($options['rate-limit'] === '' ? null : PullerOptions::rateLimit($options['rate-limit'])) : $puller->rateLimitPerMinute,
            );
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->output->writeErrorLine(json_encode(['error' => $invalidArgumentException->getMessage()], JSON_THROW_ON_ERROR));

            return 1;
        }

        $this->pullerRepository->save($updated);

        $this->output->writeLine(json_encode([
            'id' => $updated->id,
            'label' => $updated->label,
            'enabled' => $updated->enabled,
            'groups' => $updated->groups,
            'event_kinds' => array_map(static fn(EventKind $kind): string => $kind->value, $updated->eventKinds),
            'rate_limit_per_minute' => $updated->rateLimitPerMinute,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }

    private function flag(string $value): bool
    {
        return match (strtolower($value)) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw new InvalidArgumentException('The --enabled option must be 1 or 0.'),
        };
    }
}
