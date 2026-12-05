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

namespace Uphptime\Tests\Notification;

use Closure;
use Throwable;
use Uphptime\Notification\ChannelInterface;
use Uphptime\Notification\NotificationEvent;

// Records what it is asked to send; each queued outcome is thrown by the next send, and an empty queue means success.
final class FakeChannel implements ChannelInterface
{
    /** @var NotificationEvent[] */
    public array $sent = [];

    /** @var int[] */
    public array $timeouts = [];

    /** @var Throwable[] */
    private array $failures = [];

    private ?Closure $onSend = null;

    public function failNext(Throwable $failure): void
    {
        $this->failures[] = $failure;
    }

    public function onSend(callable $callback): void
    {
        $this->onSend = Closure::fromCallable($callback);
    }

    public function send(NotificationEvent $event, int $timeoutSeconds): void
    {
        $this->timeouts[] = $timeoutSeconds;

        if ($this->onSend instanceof Closure) {
            ($this->onSend)($event);
        }

        $failure = array_shift($this->failures);
        if ($failure instanceof Throwable) {
            throw $failure;
        }

        $this->sent[] = $event;
    }

    /** @return int[] */
    public function sentEventIds(): array
    {
        return array_map(static fn(NotificationEvent $event): int => $event->id, $this->sent);
    }
}
