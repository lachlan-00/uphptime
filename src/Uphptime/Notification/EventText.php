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

use DateTimeInterface;

/**
 * The wording of a notification, shared by every channel that writes prose (chat and email): one title line and a few
 * plain detail lines. Check errors are untrusted text, so they are flattened to one bounded line.
 */
final class EventText
{
    private const MAX_ERROR_LENGTH = 300;

    public static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));

        return mb_strlen($text) > self::MAX_ERROR_LENGTH ? mb_substr($text, 0, self::MAX_ERROR_LENGTH - 1) . '…' : $text;
    }

    /** @return string[] plain lines, no markup */
    public static function details(NotificationEvent $event): array
    {
        $lines = [];
        if ($event->kind === EventKind::Down) {
            $lines[] = 'Down since ' . ($event->downSince ?? $event->occurredAt)->format('Y-m-d H:i:s T');
            if ($event->error !== null && $event->error !== '') {
                $lines[] = 'Reason: ' . self::clean($event->error);
            }
        } else {
            $lines[] = 'Recovered at ' . $event->occurredAt->format('Y-m-d H:i:s T');
            if ($event->durationSeconds !== null) {
                $lines[] = 'Down for ' . self::duration($event->durationSeconds);
            }
        }

        $lines[] = 'Reported by ' . $event->source . ' at ' . $event->occurredAt->format(DateTimeInterface::ATOM);

        return $lines;
    }

    public static function title(NotificationEvent $event): string
    {
        $groups = $event->groups === [] ? '' : ' (' . implode(', ', $event->groups) . ')';

        return ($event->kind === EventKind::Down ? 'DOWN: ' : 'RECOVERED: ') . $event->siteName . $groups;
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }

        $parts = [];
        foreach (['d' => 86400, 'h' => 3600, 'm' => 60] as $unit => $size) {
            if ($seconds >= $size) {
                $parts[] = intdiv($seconds, $size) . $unit;
                $seconds %= $size;
            }
        }

        return implode(' ', array_slice($parts, 0, 2));
    }
}
