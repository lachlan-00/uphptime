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

use RuntimeException;

// What a channel throws when it could not deliver; the message is stored on the delivery, so it must never contain a secret.
final class DeliveryFailedException extends RuntimeException
{
    // $retryAfterSeconds is a wait the receiver asked for; the dispatcher never retries sooner than that (within a limit) or sooner than its own schedule.
    public function __construct(string $message, public readonly bool $retryable = true, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    // A permanent failure (the receiver rejected the message for good) is not retried.
    public static function permanent(string $message): self
    {
        return new self($message, false);
    }
}
