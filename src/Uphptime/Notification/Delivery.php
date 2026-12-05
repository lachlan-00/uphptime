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

// One event to be sent over one channel, and how that is going; the id is assigned by the repository and is 0 until then.
final class Delivery
{
    public function __construct(
        public readonly int $id,
        public readonly int $eventId,
        public readonly string $channel,
        public readonly string $siteId,
        public readonly DeliveryStatus $status,
        public readonly int $attempts,
        public readonly DateTimeImmutable $nextAttemptAt,
        public readonly ?string $lastError,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $sentAt = null,
    ) {}

    public static function pending(NotificationEvent $event, string $channel, DateTimeImmutable $now): self
    {
        return new self(0, $event->id, $channel, $event->siteId, DeliveryStatus::Pending, 0, $now, null, $now);
    }

    // Dead without an attempt, for a delivery that can never be tried (its channel or event is gone).
    public function abandoned(string $reason): self
    {
        return new self($this->id, $this->eventId, $this->channel, $this->siteId, DeliveryStatus::Dead, $this->attempts, $this->nextAttemptAt, $reason, $this->createdAt);
    }

    // After a failed attempt: tried again at $retryAt, or dead (with $retryAt null) once there are no attempts left.
    public function failed(string $error, ?DateTimeImmutable $retryAt): self
    {
        return new self(
            $this->id,
            $this->eventId,
            $this->channel,
            $this->siteId,
            $retryAt instanceof DateTimeImmutable ? DeliveryStatus::Failed : DeliveryStatus::Dead,
            $this->attempts + 1,
            $retryAt ?? $this->nextAttemptAt,
            $error,
            $this->createdAt,
        );
    }

    public function sent(DateTimeImmutable $at): self
    {
        return new self($this->id, $this->eventId, $this->channel, $this->siteId, DeliveryStatus::Sent, $this->attempts + 1, $this->nextAttemptAt, null, $this->createdAt, $at);
    }

    // Final without an attempt, because it was deliberately not sent; $reason says why.
    public function suppressed(string $reason): self
    {
        return new self($this->id, $this->eventId, $this->channel, $this->siteId, DeliveryStatus::Suppressed, $this->attempts, $this->nextAttemptAt, $reason, $this->createdAt);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->eventId,
            'channel' => $this->channel,
            'site_id' => $this->siteId,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'next_attempt_at' => $this->nextAttemptAt->format(DATE_ATOM),
            'last_error' => $this->lastError,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'sent_at' => $this->sentAt?->format(DATE_ATOM),
        ];
    }

    public function withId(int $id): self
    {
        return new self($id, $this->eventId, $this->channel, $this->siteId, $this->status, $this->attempts, $this->nextAttemptAt, $this->lastError, $this->createdAt, $this->sentAt);
    }
}
