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
use Uphptime\Secret\SecretStore;

/**
 * Type "command". Settings: "command" (a list: absolute path of the executable, then its fixed arguments),
 * optional "timeout_seconds" (can only shorten notify_request_timeout_seconds) and optional "secret_env"
 * (environment variable => secret name, so the command gets a secret without it appearing in node.json).
 */
final class CommandChannelFactory implements ChannelFactoryInterface
{
    private const ALLOWED_SETTINGS = ['command', 'timeout_seconds', 'secret_env'];

    private const PASSED_THROUGH_VARIABLES = ['PATH', 'SystemRoot', 'TEMP', 'TMP', 'LANG', 'TZ'];

    private const SECRET_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const VARIABLE_PATTERN = '/^[A-Z][A-Z0-9_]{0,63}$/D';

    public function __construct(private readonly SecretStore $secrets) {}

    public function create(ChannelConfig $config): ChannelInterface
    {
        if (!function_exists('proc_open')) {
            throw new InvalidArgumentException(sprintf('Channel "%s": proc_open is disabled in PHP, so a command cannot be run.', $config->name));
        }

        foreach (array_keys($config->settings) as $setting) {
            if (!in_array($setting, self::ALLOWED_SETTINGS, true)) {
                throw new InvalidArgumentException(sprintf('Channel "%s": unknown setting "%s" (use command, timeout_seconds or secret_env).', $config->name, $setting));
            }
        }

        return new CommandChannel(
            $config->name,
            $this->command($config),
            $this->secretEnvironment($config),
            $this->timeout($config),
            $this->secrets,
            $this->baseEnvironment(),
        );
    }

    public function type(): string
    {
        return 'command';
    }

    /** @return array<string, string> */
    private function baseEnvironment(): array
    {
        $environment = [];

        foreach (self::PASSED_THROUGH_VARIABLES as $variable) {
            $value = getenv($variable);
            if (is_string($value) && $value !== '') {
                $environment[$variable] = $value;
            }
        }

        return $environment + (isset($environment['PATH']) ? [] : ['PATH' => '/usr/local/bin:/usr/bin:/bin']);
    }

    /** @return list<string> */
    private function command(ChannelConfig $config): array
    {
        $command = $config->settings['command'] ?? null;
        if (!is_array($command) || $command === [] || !array_is_list($command)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "command" must be a list: the executable, then its arguments.', $config->name));
        }

        foreach ($command as $part) {
            if (!is_string($part) || $part === '' || str_contains($part, "\0")) {
                throw new InvalidArgumentException(sprintf('Channel "%s": every part of "command" must be a non-empty string.', $config->name));
            }
        }

        if (preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $command[0]) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": the executable must be an absolute path, not a name looked up in PATH.', $config->name));
        }

        return $command;
    }

    /** @return array<string, string> */
    private function secretEnvironment(ChannelConfig $config): array
    {
        $secretEnvironment = $config->settings['secret_env'] ?? [];
        if (!is_array($secretEnvironment) || ($secretEnvironment !== [] && array_is_list($secretEnvironment))) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "secret_env" must be an object of environment variable => secret name.', $config->name));
        }

        $checked = [];
        foreach ($secretEnvironment as $variable => $secretName) {
            $variable = (string) $variable;

            if (preg_match(self::VARIABLE_PATTERN, $variable) !== 1 || str_starts_with($variable, 'UPHPTIME_')) {
                throw new InvalidArgumentException(sprintf('Channel "%s": "%s" is not a usable environment variable name (capitals, digits and "_", not starting with UPHPTIME_).', $config->name, $variable));
            }

            if (!is_string($secretName) || preg_match(self::SECRET_NAME_PATTERN, $secretName) !== 1) {
                throw new InvalidArgumentException(sprintf('Channel "%s": the secret name for %s must be lowercase letters, digits and underscores.', $config->name, $variable));
            }

            $checked[$variable] = $secretName;
        }

        return $checked;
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
