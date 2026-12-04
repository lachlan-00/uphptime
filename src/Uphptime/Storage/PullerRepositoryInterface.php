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

namespace Uphptime\Storage;

use DateTimeImmutable;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;

// Pullers with their keys; the last-seen fields are written only by recordSeen(), so an admin edit never clobbers them.
interface PullerRepositoryInterface
{
    /** @return Puller[] */
    public function all(): array;

    public function find(string $id): ?Puller;

    /** @return array{puller: Puller, key: PullerKey}|null */
    public function findByKeyId(string $keyId): ?array;

    // Stamps the puller and the key it used as seen now, with the cursor the client reported as handled.
    public function recordSeen(string $pullerId, string $keyId, DateTimeImmutable $at, int $cursor): void;

    public function remove(string $id): void;

    // Inserts or replaces the puller and its keys, leaving stored last-seen and key last-used values untouched.
    public function save(Puller $puller): void;
}
