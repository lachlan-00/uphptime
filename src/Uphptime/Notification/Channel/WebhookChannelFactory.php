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
 * Type "webhook". Settings: exactly one of "url" or "url_secret" (the name of a secret holding the URL, for receivers
 * like Power Automate whose URL is itself a credential); optional "signing_secret" (name of the secret that signs
 * requests), "format" (json, slack or teams), "allow_http" (true to permit plain http) and "timeout_seconds" (can only shorten notify_request_timeout_seconds).
 */
final class WebhookChannelFactory implements ChannelFactoryInterface
{
    private const ALLOWED_SETTINGS = ['url', 'url_secret', 'signing_secret', 'allow_http', 'timeout_seconds', 'format'];

    private const SECRET_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    public function __construct(
        private readonly SecretStore $secrets,
        private readonly HttpPosterInterface $poster,
        private readonly ClockInterface $clock,
    ) {}

    public function create(ChannelConfig $config): ChannelInterface
    {
        foreach (array_keys($config->settings) as $setting) {
            if (!in_array($setting, self::ALLOWED_SETTINGS, true)) {
                throw new InvalidArgumentException(sprintf('Channel "%s": unknown setting "%s" (use url or url_secret, signing_secret, allow_http, format or timeout_seconds).', $config->name, $setting));
            }
        }

        $allowHttp = $config->settings['allow_http'] ?? false;
        if (!is_bool($allowHttp)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "allow_http" must be true or false.', $config->name));
        }

        $format = $config->settings['format'] ?? 'json';
        if (!is_string($format) || !in_array($format, WebhookPayload::FORMATS, true)) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "format" must be one of %s.', $config->name, implode(', ', WebhookPayload::FORMATS)));
        }

        $hasUrl       = array_key_exists('url', $config->settings);
        $hasUrlSecret = array_key_exists('url_secret', $config->settings);
        if ($hasUrl === $hasUrlSecret) {
            throw new InvalidArgumentException(sprintf('Channel "%s": set exactly one of "url" or "url_secret".', $config->name));
        }

        $url = null;
        if ($hasUrl) {
            $url = $config->settings['url'];
            if (!is_string($url)) {
                throw new InvalidArgumentException(sprintf('Channel "%s": "url" must be a string.', $config->name));
            }

            $problem = WebhookUrl::problem($url, $allowHttp);
            if ($problem !== null) {
                throw new InvalidArgumentException(sprintf('Channel "%s": the url %s.', $config->name, $problem));
            }
        }

        return new WebhookChannel(
            $url,
            $hasUrlSecret ? $this->secretName($config, 'url_secret') : null,
            array_key_exists('signing_secret', $config->settings) ? $this->secretName($config, 'signing_secret') : null,
            $allowHttp,
            $this->timeout($config),
            $this->secrets,
            $this->poster,
            $this->clock,
            $format,
        );
    }

    public function type(): string
    {
        return 'webhook';
    }

    private function secretName(ChannelConfig $config, string $setting): string
    {
        $name = $config->settings[$setting];
        if (!is_string($name) || preg_match(self::SECRET_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Channel "%s": "%s" must name a secret (lowercase letters, digits and underscores).', $config->name, $setting));
        }

        return $name;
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
