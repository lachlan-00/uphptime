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

namespace Uphptime\Notification;

use DateTimeImmutable;
use DateTimeInterface;

// One confirmed down or recovered notification, immutable once stored; the id is assigned by the repository and is 0 until then.
final class NotificationEvent
{
    /** @param string[] $groups */
    public function __construct(
        public readonly int $id,
        public readonly EventKind $kind,
        public readonly string $siteId,
        public readonly string $siteName,
        public readonly array $groups,
        public readonly DateTimeImmutable $occurredAt,
        public readonly ?DateTimeImmutable $downSince,
        public readonly ?int $durationSeconds,
        public readonly ?string $error,
        public readonly string $source,
    ) {}

    // The wire shape shared by the feed API and the events:list command.
    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'site_id' => $this->siteId,
            'site_name' => $this->siteName,
            'groups' => $this->groups,
            'occurred_at' => $this->occurredAt->format(DateTimeInterface::ATOM),
            'down_since' => $this->downSince?->format(DateTimeInterface::ATOM),
            'duration_seconds' => $this->durationSeconds,
            'error' => $this->error,
            'source' => $this->source,
        ];
    }

    public function withId(int $id): self
    {
        return new self($id, $this->kind, $this->siteId, $this->siteName, $this->groups, $this->occurredAt, $this->downSince, $this->durationSeconds, $this->error, $this->source);
    }
}
