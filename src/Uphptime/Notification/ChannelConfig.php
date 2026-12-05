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

use InvalidArgumentException;

// One entry of notify_channels: the filters shared by every channel type, and the type's own settings untouched.
final class ChannelConfig
{
    public const NAME_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/D';

    /**
     * @param string[] $groups an empty list means every group
     * @param EventKind[] $eventKinds an empty list means every kind
     * @param array<string, mixed> $settings
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool $enabled,
        public readonly array $groups,
        public readonly array $eventKinds,
        public readonly array $settings,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromArray(string $name, array $raw): self
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel name "%s" must be lowercase letters, digits, "_" or "-", starting with a letter (32 characters at most).', $name));
        }

        $type = $raw['type'] ?? null;
        if (!is_string($type) || $type === '') {
            throw new InvalidArgumentException(sprintf('Channel "%s" needs a "type".', $name));
        }

        $enabled = $raw['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "enabled" must be true or false.', $name));
        }

        $settings = $raw;
        unset($settings['type'], $settings['enabled'], $settings['groups'], $settings['events']);

        return new self($name, $type, $enabled, self::strings($name, 'groups', $raw['groups'] ?? []), self::kinds($name, $raw['events'] ?? []), $settings);
    }

    /** @return EventKind[] */
    private static function kinds(string $name, mixed $value): array
    {
        $kinds = [];
        foreach (self::strings($name, 'events', $value) as $kind) {
            $parsed = EventKind::tryFrom($kind);
            if (!$parsed instanceof EventKind) {
                throw new InvalidArgumentException(sprintf('Channel "%s": unknown event kind "%s" (use down or recovered).', $name, $kind));
            }

            $kinds[] = $parsed;
        }

        return $kinds;
    }

    /** @return string[] */
    private static function strings(string $name, string $key, mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "%s" must be a list of strings.', $name, $key));
        }

        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new InvalidArgumentException(sprintf('Channel "%s": "%s" must be a list of strings.', $name, $key));
            }
        }

        return $value;
    }

    public function allowsEvent(NotificationEvent $event): bool
    {
        if ($this->eventKinds !== [] && !in_array($event->kind, $this->eventKinds, true)) {
            return false;
        }

        return $this->groups === [] || array_intersect($this->groups, $event->groups) !== [];
    }
}
