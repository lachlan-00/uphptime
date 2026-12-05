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

namespace Uphptime\Notification\Smtp;

// One complete server reply: the three-digit code and the text of each of its lines.
final class SmtpReply
{
    /** @param string[] $lines */
    public function __construct(
        public readonly int $code,
        public readonly array $lines,
    ) {}

    // The capability keywords of an EHLO reply (the first line is the greeting, not a capability), upper-cased.
    /** @return string[] */
    public function capabilities(): array
    {
        return array_map(static fn(string $line): string => strtoupper($line), array_slice($this->lines, 1));
    }

    public function text(): string
    {
        return implode(' ', $this->lines);
    }
}
