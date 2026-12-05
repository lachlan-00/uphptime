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

use RuntimeException;
use Uphptime\Pinger\EgressPolicyException;

interface SmtpStreamFactoryInterface
{
    /**
     * @param bool $implicitTls true to speak TLS from the first byte (port 465 style)
     * @param float $timeoutSeconds the budget for the whole conversation, not per read
     * @throws RuntimeException when the host cannot be resolved or reached
     * @throws EgressPolicyException when the target is not allowed
     */
    public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream;
}
