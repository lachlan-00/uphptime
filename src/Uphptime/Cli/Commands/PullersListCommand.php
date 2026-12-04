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

use DateTimeImmutable;
use DateTimeInterface;
use Uphptime\Cli\CommandInterface;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Storage\PullerRepositoryInterface;
use Uphptime\Support\ClockInterface;

// Lists pullers with their keys and when each last polled, never a secret or its hash.
final class PullersListCommand implements CommandInterface
{
    public function __construct(
        private readonly PullerRepositoryInterface $pullerRepository,
        private readonly ClockInterface $clock,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $now  = $this->clock->now();
        $rows = array_map(fn(Puller $puller): array => $this->pullerToArray($puller, $now), $this->pullerRepository->all());

        $this->output->writeLine(json_encode($rows, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }

    /** @return array<string, mixed> */
    private function keyToArray(PullerKey $key, DateTimeImmutable $now): array
    {
        return [
            'key_id' => $key->keyId,
            'enabled' => $key->enabled,
            'usable' => $key->isUsableAt($now),
            'created_at' => $key->createdAt->format(DateTimeInterface::ATOM),
            'expires_at' => $key->expiresAt?->format(DateTimeInterface::ATOM),
            'last_used_at' => $key->lastUsedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function pullerToArray(Puller $puller, DateTimeImmutable $now): array
    {
        return [
            'id' => $puller->id,
            'label' => $puller->label,
            'enabled' => $puller->enabled,
            'scopes' => $puller->scopes,
            'groups' => $puller->groups,
            'event_kinds' => array_map(static fn(EventKind $kind): string => $kind->value, $puller->eventKinds),
            'rate_limit_per_minute' => $puller->rateLimitPerMinute,
            'last_seen_at' => $puller->lastSeenAt?->format(DateTimeInterface::ATOM),
            'last_cursor' => $puller->lastCursor,
            'last_key_id' => $puller->lastKeyId,
            'keys' => array_map(fn(PullerKey $key): array => $this->keyToArray($key, $now), $puller->keys),
        ];
    }
}
