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

use RuntimeException;
use Uphptime\Notification\ChannelInterface;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\Http\HttpPosterInterface;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\ClockInterface;

/**
 * POSTs the event to a URL, as raw JSON or (format slack / teams) as a chat message. With a signing secret the request carries
 * X-Uphptime-Signature: sha256=HMAC-SHA256(secret, "<X-Uphptime-Timestamp>.<raw body>"), so a receiver can check both
 * who sent it and how old it is. 2xx is delivered; 408, 429 and 5xx (and any transport failure) are retried,
 * honouring Retry-After; any other status, including a redirect, is final.
 */
final class WebhookChannel implements ChannelInterface
{
    private const RETRYABLE_STATUSES = [408, 429];

    /**
     * @param string|null $url the literal URL, or null when it is read from the secret named by $urlSecret
     * @param string|null $urlSecret the secret holding the URL, for receivers whose URL is itself a credential
     * @param string|null $signingSecret the name of the secret that signs requests, or null for unsigned
     */
    public function __construct(
        private readonly ?string $url,
        private readonly ?string $urlSecret,
        private readonly ?string $signingSecret,
        private readonly bool $allowHttp,
        private readonly ?int $timeoutCapSeconds,
        private readonly SecretStore $secrets,
        private readonly HttpPosterInterface $poster,
        private readonly ClockInterface $clock,
        private readonly string $format = 'json',
    ) {}

    public function send(NotificationEvent $event, int $timeoutSeconds): void
    {
        $timeout   = max(1, $this->timeoutCapSeconds === null ? $timeoutSeconds : min($timeoutSeconds, $this->timeoutCapSeconds));
        $url       = $this->resolveUrl();
        $body      = json_encode(WebhookPayload::build($this->format, $event), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) $this->clock->now()->getTimestamp();

        $headers = [
            'Content-Type: application/json',
            'X-Uphptime-Event-Id: ' . $event->id,
            'X-Uphptime-Timestamp: ' . $timestamp,
        ];

        if ($this->signingSecret !== null) {
            $secret = $this->secrets->get($this->signingSecret) ?? throw new DeliveryFailedException(sprintf('Secret "%s" is not set.', $this->signingSecret));

            $headers[] = 'X-Uphptime-Signature: sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        }

        try {
            $result = $this->poster->post($url, $headers, $body, (float) $timeout);
        } catch (EgressPolicyException $egressPolicyException) {
            throw new DeliveryFailedException($egressPolicyException->getMessage());
        } catch (RuntimeException $runtimeException) {
            throw new DeliveryFailedException($runtimeException->getMessage());
        }

        $status = $result->statusCode;
        if ($status >= 200 && $status < 300) {
            return;
        }

        if ($status >= 500 || in_array($status, self::RETRYABLE_STATUSES, true) || $status < 200) {
            throw new DeliveryFailedException(sprintf('The webhook answered HTTP %d.', $status), true, $result->retryAfterSeconds);
        }

        if ($status < 400) {
            throw DeliveryFailedException::permanent(sprintf('The webhook answered HTTP %d, a redirect; redirects are not followed, so update the URL.', $status));
        }

        throw DeliveryFailedException::permanent(sprintf('The webhook rejected the event with HTTP %d.', $status));
    }

    // The error messages here never include the URL, which may hold a token.
    private function resolveUrl(): string
    {
        $url = $this->url;
        if ($url === null) {
            $name = (string) $this->urlSecret;
            $url  = $this->secrets->get($name) ?? throw new DeliveryFailedException(sprintf('Secret "%s" is not set.', $name));
        }

        $problem = WebhookUrl::problem($url, $this->allowHttp);
        if ($problem !== null) {
            throw new DeliveryFailedException('The webhook URL ' . $problem . '.');
        }

        return $url;
    }
}
