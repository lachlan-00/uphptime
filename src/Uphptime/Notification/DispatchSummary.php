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

// What one dispatcher pass did.
final class DispatchSummary
{
    /** @param array<string, string> $channelErrors */
    public function __construct(
        public readonly int $enqueued = 0,
        public readonly int $sent = 0,
        public readonly int $retrying = 0,
        public readonly int $dead = 0,
        public readonly int $held = 0,
        public readonly bool $budgetExhausted = false,
        public readonly array $channelErrors = [],
        public readonly int $suppressed = 0,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'enqueued' => $this->enqueued,
            'sent' => $this->sent,
            'retrying' => $this->retrying,
            'dead' => $this->dead,
            'held' => $this->held,
            'suppressed' => $this->suppressed,
            'budget_exhausted' => $this->budgetExhausted,
            'channel_errors' => (object) $this->channelErrors,
        ];
    }
}
