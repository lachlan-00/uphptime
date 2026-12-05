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
use Uphptime\Notification\Http\HttpPosterInterface;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\ClockInterface;

/**
 * Type "graph_mail". Settings (all required unless noted): "tenant_id" (directory GUID or domain), "client_id" (the app
 * registration's GUID), "client_secret" (the name of the secret holding the client secret), "from" (the mailbox that
 * sends), "to" (one address or a list of up to 20); optional "save_to_sent_items" (default false) and "timeout_seconds".
 */
final class GraphMailChannelFactory implements ChannelFactoryInterface
{
    private const ALLOWED_SETTINGS = ['tenant_id', 'client_id', 'client_secret', 'from', 'to', 'save_to_sent_items', 'timeout_seconds'];

    private const GUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private const MAX_RECIPIENTS = 20;

    private const SECRET_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const TENANT_PATTERN = '/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D';

    public function __construct(
        private readonly SecretStore $secrets,
        private readonly HttpPosterInterface $poster,
        private readonly ClockInterface $clock,
    ) {}

    public function create(ChannelConfig $config): ChannelInterface
    {
        foreach (array_keys($config->settings) as $setting) {
            if (!in_array($setting, self::ALLOWED_SETTINGS, true)) {
                throw new InvalidArgumentException(sprintf('Channel "%s": unknown setting "%s" (use %s).', $config->name, $setting, implode(', ', self::ALLOWED_SETTINGS)));
            }
        }

        $tenant = $this->string($config, 'tenant_id');
        if (preg_match(self::GUID_PATTERN, $tenant) !== 1 && preg_match(self::TENANT_PATTERN, $tenant) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "tenant_id" must be the directory ID or its domain name.', $config->name));
        }

        $clientId = $this->string($config, 'client_id');
        if (preg_match(self::GUID_PATTERN, $clientId) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "client_id" must be the application (client) ID, a GUID.', $config->name));
        }

        $secret = $this->string($config, 'client_secret');
        if (preg_match(self::SECRET_NAME_PATTERN, $secret) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "client_secret" must name a secret (lowercase letters, digits and underscores).', $config->name));
        }

        $save = $config->settings['save_to_sent_items'] ?? false;
        if (!is_bool($save)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "save_to_sent_items" must be true or false.', $config->name));
        }

        return new GraphMailChannel(
            $tenant,
            $clientId,
            $secret,
            $this->address($config, $this->string($config, 'from'), 'from'),
            $this->recipients($config),
            $save,
            $this->timeout($config),
            $this->secrets,
            $this->poster,
            $this->clock,
        );
    }

    public function type(): string
    {
        return 'graph_mail';
    }

    private function address(ChannelConfig $config, string $address, string $setting): string
    {
        if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "%s" holds an invalid email address.', $config->name, $setting));
        }

        return $address;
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
