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

/**
 * An SMTP connection over a real socket, with one deadline for everything: each read and write is allowed only the
 * time that is left, so a server that dribbles bytes cannot hold the dispatcher past its budget.
 */
final class SocketSmtpStream implements SmtpStream
{
    private const MAX_LINE_BYTES = 1000;

    /**
     * @param resource $socket
     * @param float $deadline an absolute microtime(true) value
     */
    public function __construct(
        private $socket,
        private readonly float $deadline,
    ) {}

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    public function readLine(): string
    {
        $this->applyTimeout();
        $line = fgets($this->socket, self::MAX_LINE_BYTES + 2);
        if ($line === false) {
            throw new RuntimeException($this->timedOut() ? 'The SMTP server did not answer in time.' : 'The SMTP server closed the connection.');
        }

        if (!str_ends_with($line, "\n")) {
            throw new RuntimeException('The SMTP server sent a reply line that is too long.');
        }

        return rtrim($line, "\r\n");
    }

    public function startTls(): void
    {
        $this->applyTimeout();
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        $result = @stream_socket_enable_crypto($this->socket, true, $method);
        if ($result !== true) {
            throw new RuntimeException('The TLS handshake with the SMTP server failed (check the certificate matches the host).');
        }
    }

    public function write(string $data): void
    {
        $length = strlen($data);
        for ($offset = 0; $offset < $length;) {
            $this->applyTimeout();
            $written = fwrite($this->socket, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException($this->timedOut() ? 'The SMTP server did not accept data in time.' : 'The SMTP connection was lost while sending.');
            }

            $offset += $written;
        }
    }

    private function applyTimeout(): void
    {
        $left = $this->deadline - microtime(true);
        if ($left <= 0) {
            throw new RuntimeException('The SMTP conversation ran out of time.');
        }

        stream_set_timeout($this->socket, (int) $left, (int) (($left - floor($left)) * 1_000_000));
    }

    private function timedOut(): bool
    {
        $meta = stream_get_meta_data($this->socket);

        return $meta['timed_out'];
    }
}
