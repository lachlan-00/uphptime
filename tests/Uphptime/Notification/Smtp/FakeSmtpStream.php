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

namespace Uphptime\Tests\Notification\Smtp;

use RuntimeException;
use Uphptime\Notification\Smtp\SmtpStream;

// Answers from a script of server lines and records everything the client writes, with TLS upgrades marked in the log.
final class FakeSmtpStream implements SmtpStream
{
    public bool $closed = false;

    /** @var string[] everything written, plus "<STARTTLS>" where the connection was upgraded */
    public array $log = [];

    /** @param string[] $script server lines in the order they will be read */
    public function __construct(private array $script) {}

    public function close(): void
    {
        $this->closed = true;
    }

    /** @return string[] the commands written, one per entry, line endings removed */
    public function commands(): array
    {
        return array_map(static fn(string $entry): string => rtrim($entry, "\r\n"), $this->log);
    }

    public function readLine(): string
    {
        $line = array_shift($this->script);
        if ($line === null) {
            throw new RuntimeException('The SMTP server closed the connection.');
        }

        return $line;
    }

    public function startTls(): void
    {
        $this->log[] = '<STARTTLS>';
    }

    public function write(string $data): void
    {
        $this->log[] = $data;
    }
}
