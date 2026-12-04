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
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;

// A consumer of the event feed: its access keys plus the server-side filters limiting what it may read.
final class Puller
{
    public const SCOPE_EVENTS_READ = 'events:read';

    /**
     * @param string[] $scopes
     * @param string[] $groups an empty list means every group
     * @param EventKind[] $eventKinds an empty list means every kind
     * @param PullerKey[] $keys
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly bool $enabled,
        public readonly array $scopes,
        public readonly array $groups,
        public readonly array $eventKinds,
        public readonly ?int $rateLimitPerMinute,
        public readonly array $keys,
        public readonly ?DateTimeImmutable $lastSeenAt = null,
        public readonly ?int $lastCursor = null,
        public readonly ?string $lastKeyId = null,
    ) {}

    /** @return string[] */
    public static function allowedScopes(): array
    {
        return [self::SCOPE_EVENTS_READ];
    }

    public function allowsEvent(NotificationEvent $event): bool
    {
        if ($this->eventKinds !== [] && !in_array($event->kind, $this->eventKinds, true)) {
            return false;
        }

        return $this->groups === [] || array_intersect($this->groups, $event->groups) !== [];
    }

    public function findKey(string $keyId): ?PullerKey
    {
        foreach ($this->keys as $key) {
            if ($key->keyId === $keyId) {
                return $key;
            }
        }

        return null;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** @param PullerKey[] $keys */
    public function withKeys(array $keys): self
    {
        return new self($this->id, $this->label, $this->enabled, $this->scopes, $this->groups, $this->eventKinds, $this->rateLimitPerMinute, $keys, $this->lastSeenAt, $this->lastCursor, $this->lastKeyId);
    }

    /**
     * @param string[] $groups
     * @param EventKind[] $eventKinds
     */
    public function withSettings(string $label, bool $enabled, array $groups, array $eventKinds, ?int $rateLimitPerMinute): self
    {
        return new self($this->id, $label, $enabled, $this->scopes, $groups, $eventKinds, $rateLimitPerMinute, $this->keys, $this->lastSeenAt, $this->lastCursor, $this->lastKeyId);
    }
}
