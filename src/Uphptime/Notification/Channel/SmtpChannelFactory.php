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

namespace Uphptime\Notification\Channel;

use InvalidArgumentException;
use Uphptime\Notification\ChannelConfig;
use Uphptime\Notification\ChannelFactoryInterface;
use Uphptime\Notification\ChannelInterface;
use Uphptime\Notification\Smtp\SmtpStreamFactoryInterface;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\ClockInterface;

/**
 * Type "smtp". Settings: "host", "from" and "to" (one address or up to 20) are required; "port" (default 587 for
 * starttls, 465 for tls, 25 for none), "tls" (none, starttls (default) or tls), "auth" (none (default), login or plain,
 * which also need "username" and "password_secret", the name of a secret, and refuse tls "none" so a password is never
 * sent in clear), "ehlo_name" and "timeout_seconds".
 */
final class SmtpChannelFactory implements ChannelFactoryInterface
{
    private const ADDRESS_PATTERN  = '/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]{1,64}@[A-Za-z0-9.-]{1,253}$/D';
    private const ALLOWED_SETTINGS = ['host', 'port', 'tls', 'auth', 'username', 'password_secret', 'from', 'to', 'ehlo_name', 'timeout_seconds'];

    private const DEFAULT_PORTS = ['none' => 25, 'starttls' => 587, 'tls' => 465];

    private const HOST_PATTERN = '/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D';

    private const MAX_RECIPIENTS = 20;

    private const SECRET_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    public function __construct(
        private readonly SecretStore $secrets,
        private readonly SmtpStreamFactoryInterface $streams,
        private readonly ClockInterface $clock,
    ) {}

    public function create(ChannelConfig $config): ChannelInterface
    {
        foreach (array_keys($config->settings) as $setting) {
            if (!in_array($setting, self::ALLOWED_SETTINGS, true)) {
                throw new InvalidArgumentException(sprintf('Channel "%s": unknown setting "%s" (use %s).', $config->name, $setting, implode(', ', self::ALLOWED_SETTINGS)));
            }
        }

        $host = $this->string($config, 'host');
        if (filter_var($host, FILTER_VALIDATE_IP) === false && preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "host" must be a host name or IP address.', $config->name));
        }

        $tls  = $this->choice($config, 'tls', ['none', 'starttls', 'tls'], 'starttls');
        $auth = $this->choice($config, 'auth', ['none', 'login', 'plain'], 'none');

        $username       = null;
        $passwordSecret = null;
        if ($auth === 'none') {
            if (array_key_exists('username', $config->settings) || array_key_exists('password_secret', $config->settings)) {
                throw new InvalidArgumentException(sprintf('Channel "%s": "username" and "password_secret" only apply when "auth" is login or plain.', $config->name));
            }
        } else {
            if ($tls === 'none') {
                throw new InvalidArgumentException(sprintf('Channel "%s": "auth" needs "tls" set to starttls or tls, so the password is never sent in clear.', $config->name));
            }

            $username = $this->string($config, 'username');
            if (strlen($username) > 256 || preg_match('/[\x00-\x1F\x7F]/', $username) === 1) {
                throw new InvalidArgumentException(sprintf('Channel "%s": "username" is not valid.', $config->name));
            }

            $passwordSecret = $this->string($config, 'password_secret');
            if (preg_match(self::SECRET_NAME_PATTERN, $passwordSecret) !== 1) {
                throw new InvalidArgumentException(sprintf('Channel "%s": "password_secret" must name a secret (lowercase letters, digits and underscores).', $config->name));
            }
        }

        $port = $config->settings['port'] ?? self::DEFAULT_PORTS[$tls];
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "port" must be a whole number from 1 to 65535.', $config->name));
        }

        $ehlo = $config->settings['ehlo_name'] ?? $this->defaultEhloName();
        if (!is_string($ehlo) || preg_match(self::HOST_PATTERN, $ehlo) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "ehlo_name" must be a host name.', $config->name));
        }

        return new SmtpChannel(
            $host,
            $port,
            $tls,
            $auth,
            $username,
            $passwordSecret,
            $this->address($config, $this->string($config, 'from'), 'from'),
            $this->recipients($config),
            $ehlo,
            $this->timeout($config),
            $this->secrets,
            $this->streams,
            $this->clock,
        );
    }

    public function type(): string
    {
        return 'smtp';
    }

    private function address(ChannelConfig $config, string $address, string $setting): string
    {
        // Stricter than FILTER_VALIDATE_EMAIL on purpose: no quoted local parts, no angle brackets, no whitespace.
        if (preg_match(self::ADDRESS_PATTERN, $address) !== 1 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "%s" holds an invalid email address.', $config->name, $setting));
        }

        return $address;
    }

    /** @param string[] $allowed */
    private function choice(ChannelConfig $config, string $setting, array $allowed, string $default): string
    {
        $value = $config->settings[$setting] ?? $default;
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "%s" must be one of %s.', $config->name, $setting, implode(', ', $allowed)));
        }

        return $value;
    }

    private function defaultEhloName(): string
    {
        $name = gethostname();

        return is_string($name) && preg_match(self::HOST_PATTERN, $name) === 1 ? $name : 'localhost';
    }

    /** @return non-empty-list<string> */
    private function recipients(ChannelConfig $config): array
    {
        $to = $config->settings['to'] ?? null;
        if (is_string($to)) {
            $to = [$to];
        }

        if (!is_array($to) || $to === [] || !array_is_list($to) || count($to) > self::MAX_RECIPIENTS) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "to" must be an address or a list of 1 to %d addresses.', $config->name, self::MAX_RECIPIENTS));
        }

        $out = [];
        foreach ($to as $address) {
            $out[] = $this->address($config, is_string($address) ? $address : '', 'to');
        }

        return $out;
    }

    private function string(ChannelConfig $config, string $setting): string
    {
        $value = $config->settings[$setting] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('Channel "%s": "%s" is required and must be a string.', $config->name, $setting));
        }

        return $value;
    }

    private function timeout(ChannelConfig $config): ?int
    {
        if (!array_key_exists('timeout_seconds', $config->settings)) {
            return null;
        }

        $timeout = $config->settings['timeout_seconds'];
        if (!is_int($timeout) || $timeout < 1 || $timeout > 300) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "timeout_seconds" must be a whole number from 1 to 300.', $config->name));
        }

        return $timeout;
    }
}
