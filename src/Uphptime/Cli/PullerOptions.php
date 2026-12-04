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

namespace Uphptime\Cli;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use Uphptime\Notification\EventKind;

// Parsing and validation shared by the pullers:* commands.
final class PullerOptions
{
    /** @return string[] */
    public static function csv(string $value): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', $value)), static fn(string $item): bool => $item !== '')));
    }

    /** @return EventKind[] */
    public static function eventKinds(string $value): array
    {
        return array_map(static function (string $name): EventKind {
            $kind = EventKind::tryFrom($name);
            if ($kind === null) {
                throw new InvalidArgumentException(sprintf('Unknown event kind "%s"; expected down or recovered.', $name));
            }

            return $kind;
        }, self::csv($value));
    }

    public static function expiry(string $value): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            throw new InvalidArgumentException(sprintf('Invalid --expires date "%s".', $value));
        }
    }

    public static function id(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $value) !== 1) {
            throw new InvalidArgumentException('The --id may only contain letters, digits, dots, dashes and underscores (64 characters at most).');
        }

        return $value;
    }

    public static function rateLimit(string $value): int
    {
        if (preg_match('/^[1-9]\d{0,5}$/D', $value) !== 1) {
            throw new InvalidArgumentException('The --rate-limit must be a whole number of requests per minute.');
        }

        return (int) $value;
    }
}
