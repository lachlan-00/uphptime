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

use InvalidArgumentException;

/**
 * The channels configured under notify_channels. A broken entry is recorded as an error and left out, so one bad
 * channel never stops another, and a channel is only built when it is first used.
 */
final class ChannelRegistry
{
    /** @var array<string, ChannelInterface> */
    private array $built = [];

    /** @var array<string, ChannelConfig> */
    private array $configs = [];

    /** @var array<string, string> */
    private array $errors = [];

    /** @var array<string, ChannelFactoryInterface> */
    private array $factories = [];

    /**
     * @param array<array-key, mixed> $rawChannels the notify_channels config value
     * @param iterable<ChannelFactoryInterface> $factories
     */
    public function __construct(array $rawChannels, iterable $factories)
    {
        foreach ($factories as $factory) {
            $this->factories[$factory->type()] = $factory;
        }

        foreach ($rawChannels as $name => $raw) {
            $name = (string) $name;

            try {
                if (!is_array($raw)) {
                    throw new InvalidArgumentException(sprintf('Channel "%s" must be an object.', $name));
                }

                $config = ChannelConfig::fromArray($name, $raw);
                if (!isset($this->factories[$config->type])) {
                    throw new InvalidArgumentException(sprintf('Channel "%s" has unknown type "%s".', $name, $config->type));
                }

                $this->configs[$name] = $config;
            } catch (InvalidArgumentException $invalidArgumentException) {
                $this->errors[$name] = $invalidArgumentException->getMessage();
            }
        }
    }

    // Builds (once) and returns the channel; throws InvalidArgumentException when it is unknown or its settings are wrong.
    public function channel(string $name): ChannelInterface
    {
        if (isset($this->built[$name])) {
            return $this->built[$name];
        }

        $config = $this->configs[$name] ?? throw new InvalidArgumentException($this->errors[$name] ?? sprintf('No channel named "%s" is configured.', $name));

        return $this->built[$name] = $this->factories[$config->type]->create($config);
    }

    public function config(string $name): ?ChannelConfig
    {
        return $this->configs[$name] ?? null;
    }

    /** @return array<string, ChannelConfig> the valid channels by name */
    public function configs(): array
    {
        return $this->configs;
    }

    /** @return array<string, string> a message per channel entry that is broken */
    public function errors(): array
    {
        return $this->errors;
    }

    // True for a channel that is configured at all, even a broken or disabled one.
    public function isKnown(string $name): bool
    {
        return isset($this->configs[$name]) || isset($this->errors[$name]);
    }
}
