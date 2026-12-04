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

namespace Uphptime\Tests\Storage;

use DateTimeImmutable;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Storage\PullerRepositoryInterface;

// An in-memory PullerRepositoryInterface double; save() keeps stored last-seen values like the real backends.
final class InMemoryPullerRepository implements PullerRepositoryInterface
{
    /** @var array<string, Puller> */
    private array $pullers = [];

    public function all(): array
    {
        return array_values($this->pullers);
    }

    public function find(string $id): ?Puller
    {
        return $this->pullers[$id] ?? null;
    }

    public function findByKeyId(string $keyId): ?array
    {
        foreach ($this->pullers as $puller) {
            $key = $puller->findKey($keyId);
            if ($key instanceof PullerKey) {
                return ['puller' => $puller, 'key' => $key];
            }
        }

        return null;
    }

    public function recordSeen(string $pullerId, string $keyId, DateTimeImmutable $at, int $cursor): void
    {
        $puller = $this->pullers[$pullerId] ?? null;
        if (!$puller instanceof Puller) {
            return;
        }

        $keys = array_map(
            static fn(PullerKey $key): PullerKey => $key->keyId === $keyId ? new PullerKey($key->keyId, $key->secretHash, $key->enabled, $key->createdAt, $key->expiresAt, $at) : $key,
            $puller->keys,
        );

        $this->pullers[$pullerId] = new Puller($puller->id, $puller->label, $puller->enabled, $puller->scopes, $puller->groups, $puller->eventKinds, $puller->rateLimitPerMinute, $keys, $at, $cursor, $keyId);
    }

    public function remove(string $id): void
    {
        unset($this->pullers[$id]);
    }

    public function save(Puller $puller): void
    {
        $existing = $this->pullers[$puller->id] ?? null;

        if (!$existing instanceof Puller) {
            $this->pullers[$puller->id] = $puller;

            return;
        }

        $keys = array_map(
            static function (PullerKey $key) use ($existing): PullerKey {
                $stored = $existing->findKey($key->keyId);

                return $stored instanceof PullerKey ? new PullerKey($key->keyId, $key->secretHash, $key->enabled, $key->createdAt, $key->expiresAt, $stored->lastUsedAt) : $key;
            },
            $puller->keys,
        );

        $this->pullers[$puller->id] = new Puller($puller->id, $puller->label, $puller->enabled, $puller->scopes, $puller->groups, $puller->eventKinds, $puller->rateLimitPerMinute, $keys, $existing->lastSeenAt, $existing->lastCursor, $existing->lastKeyId);
    }
}
