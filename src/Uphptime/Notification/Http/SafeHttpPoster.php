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

namespace Uphptime\Notification\Http;

use DateTimeImmutable;
use RuntimeException;
use Uphptime\Pinger\DnsResolverInterface;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Pinger\EgressPolicyInterface;
use Uphptime\Pinger\PreferredIpSelector;
use Uphptime\Version;

/**
 * A POST under the same egress rules as a check: the host is resolved once, the address must pass the egress
 * policy, and curl is pinned to that address (so DNS cannot change between the check and the connect). Redirects are
 * never followed, TLS is verified, and only the first MAX_BODY_BYTES of the response body are kept. Errors never repeat the URL, which may
 * carry a secret token.
 */
final class SafeHttpPoster implements HttpPosterInterface
{
    public const MAX_BODY_BYTES = 65_536;

    private const MAX_RETRY_AFTER_SECONDS = 86_400;

    public function __construct(
        private readonly DnsResolverInterface $dnsResolver,
        private readonly EgressPolicyInterface $egressPolicy,
        private readonly PreferredIpSelector $preferredIpSelector,
        private readonly string $userAgent,
    ) {}

    // Whole seconds, or an HTTP date; anything else (or a date already past) is ignored.
    private static function parseRetryAfter(string $value): ?int
    {
        if (preg_match('/^\d{1,9}$/D', $value) === 1) {
            return min((int) $value, self::MAX_RETRY_AFTER_SECONDS);
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }

        return max(0, min($timestamp - (new DateTimeImmutable())->getTimestamp(), self::MAX_RETRY_AFTER_SECONDS));
    }

    public function post(string $url, array $headers, string $body, float $timeoutSeconds): HttpPostResult
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'], $parts['scheme'])) {
            throw new RuntimeException('The webhook URL could not be parsed.');
        }

        $scheme = strtolower($parts['scheme']);
        $host   = trim($parts['host'], '[]');
        $port   = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $isIp   = filter_var($host, FILTER_VALIDATE_IP) !== false;

        $ips = $this->dnsResolver->resolve($host);
        if ($ips === []) {
            throw new RuntimeException(sprintf('The webhook host "%s" could not be resolved.', $host));
        }

        $ip = $this->preferredIpSelector->choose($ips);
        if ($this->egressPolicy->isIpBlocked($ip)) {
            throw new EgressPolicyException(sprintf('The webhook host "%s" resolves to an address the egress policy blocks (see egress_allowed_ranges).', $host));
        }

        $retryAfter = null;
        $response   = '';
        $handle     = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize cURL.');
        }

        $timeoutMs = max(1, (int) ($timeoutSeconds * 1000));

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_USERAGENT => $this->userAgent !== '' ? $this->userAgent : Version::USER_AGENT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) < self::MAX_BODY_BYTES) {
                    $response .= substr($chunk, 0, self::MAX_BODY_BYTES - strlen($response));
                }

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(.+?)\s*$/i', $line, $matches) === 1) {
                    $retryAfter = self::parseRetryAfter($matches[1]);
                }

                return strlen($line);
            },
        ]);

        // A literal IP needs no pinning; a name is pinned to the address that was just checked.
        if (!$isIp) {
            curl_setopt($handle, CURLOPT_RESOLVE, [sprintf('%s:%d:%s', $host, $port, $ip)]);
        }

        if (curl_exec($handle) === false) {
            // curl_strerror names the failure without echoing the URL, which curl_error sometimes does.
            throw new RuntimeException(sprintf('The webhook request failed: %s.', curl_strerror(curl_errno($handle))));
        }

        return new HttpPostResult(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $retryAfter, $response);
    }
}
