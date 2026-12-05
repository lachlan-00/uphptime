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
use Uphptime\Pinger\DnsResolverInterface;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Pinger\EgressPolicyInterface;
use Uphptime\Pinger\PreferredIpSelector;

/**
 * Opens an SMTP connection under the same egress rules as a check: the host is resolved once, the address must pass
 * the egress policy, and the connection goes to that address (so DNS cannot change between the check and the connect)
 * while the certificate is still verified against the host name. TLS is TLS 1.2 or newer with verification on.
 */
final class SafeSmtpStreamFactory implements SmtpStreamFactoryInterface
{
    public function __construct(
        private readonly DnsResolverInterface $dnsResolver,
        private readonly EgressPolicyInterface $egressPolicy,
        private readonly PreferredIpSelector $preferredIpSelector,
    ) {}

    public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream
    {
        $ips = $this->dnsResolver->resolve($host);
        if ($ips === []) {
            throw new RuntimeException(sprintf('The SMTP host "%s" could not be resolved.', $host));
        }

        $ip = $this->preferredIpSelector->choose($ips);
        if ($this->egressPolicy->isIpBlocked($ip)) {
            throw new EgressPolicyException(sprintf('The SMTP host "%s" resolves to an address the egress policy blocks (see egress_allowed_ranges).', $host));
        }

        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $host,
            'SNI_enabled' => true,
            'SNI_server_name' => $host,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);

        $address = sprintf('%s://%s:%d', $implicitTls ? 'tls' : 'tcp', str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $port);
        $code    = 0;
        $message = '';
        $started = microtime(true);
        $socket  = @stream_socket_client($address, $code, $message, $timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException(sprintf('Could not connect to the SMTP server at "%s" port %d.', $host, $port));
        }

        return new SocketSmtpStream($socket, $started + $timeoutSeconds);
    }
}
