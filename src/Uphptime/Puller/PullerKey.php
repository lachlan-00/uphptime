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

namespace Uphptime\Puller;

use DateTimeImmutable;

// One access key of a puller; only the hash of its secret is ever stored.
final class PullerKey
{
    public function __construct(
        public readonly string $keyId,
        public readonly string $secretHash,
        public readonly bool $enabled,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $expiresAt = null,
        public readonly ?DateTimeImmutable $lastUsedAt = null,
    ) {}

    public function isUsableAt(DateTimeImmutable $now): bool
    {
        return $this->enabled && (!$this->expiresAt instanceof DateTimeImmutable || $this->expiresAt > $now);
    }

    public function withExpiresAt(?DateTimeImmutable $expiresAt): self
    {
        return new self($this->keyId, $this->secretHash, $this->enabled, $this->createdAt, $expiresAt, $this->lastUsedAt);
    }
}
