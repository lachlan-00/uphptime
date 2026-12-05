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

use Uphptime\Scheduling\Lockfile;

// Runs the dispatcher under its own lock, so two notify runs (or notify:run and check:run) never send the same delivery twice; check:run's lock is not involved.
final class NotificationRunner
{
    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly Lockfile $lockfile,
        private readonly int $defaultBudgetSeconds,
    ) {}

    public function defaultBudgetSeconds(): int
    {
        return $this->defaultBudgetSeconds;
    }

    // Null when another run holds the lock.
    public function run(?int $budgetSeconds = null): ?DispatchSummary
    {
        if (!$this->lockfile->acquire()) {
            return null;
        }

        try {
            return $this->dispatcher->run($budgetSeconds ?? $this->defaultBudgetSeconds);
        } finally {
            $this->lockfile->release();
        }
    }
}
