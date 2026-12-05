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

use DateTimeImmutable;
use RuntimeException;
use Uphptime\Notification\ChannelInterface;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\EventText;
use Uphptime\Notification\Http\HttpPosterInterface;
use Uphptime\Notification\Http\HttpPostResult;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\ClockInterface;

/**
 * Sends a plain-text email through Microsoft Graph: an OAuth2 client-credentials token (the client secret is read from
 * the secrets file on use), then POST /users/{from}/sendMail. No SMTP AUTH is involved. The app registration needs the
 * Mail.Send application permission, which should be limited to the one sending mailbox with an application access
 * policy. Failures are retried unless Microsoft says the request itself is wrong; no message ever carries a token, a
 * secret or a response body, only Microsoft's short error code.
 */
final class GraphMailChannel implements ChannelInterface
{
    /** Statuses worth another try: throttling, outages, and 401/403, which an operator can fix (secret, permission, policy). */
    private const RETRYABLE_STATUSES = [401, 403, 408, 429];
    private const SCOPE              = 'https://graph.microsoft.com/.default';
    private const SEND_URL           = 'https://graph.microsoft.com/v1.0/users/%s/sendMail';
    private const TOKEN_SLACK        = 60;
    private const TOKEN_URL          = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';

    private ?string $token                     = null;
    private ?DateTimeImmutable $tokenExpiresAt = null;

    /** @param string[] $to */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $from,
        private readonly array $to,
        private readonly bool $saveToSentItems,
        private readonly ?int $timeoutCapSeconds,
        private readonly SecretStore $secrets,
        private readonly HttpPosterInterface $poster,
        private readonly ClockInterface $clock,
    ) {}

    public function send(NotificationEvent $event, int $timeoutSeconds): void
    {
        $timeout = max(1, $this->timeoutCapSeconds === null ? $timeoutSeconds : min($timeoutSeconds, $this->timeoutCapSeconds));
        $token   = $this->accessToken((float) $timeout);

        $message = [
            'message' => [
                'subject' => '[uPHPtime] ' . EventText::title($event),
                'body' => ['contentType' => 'Text', 'content' => implode("\n", EventText::details($event)) . "\n"],
                'toRecipients' => array_map(static fn(string $address): array => ['emailAddress' => ['address' => $address]], $this->to),
            ],
            'saveToSentItems' => $this->saveToSentItems,
        ];

        $result = $this->post(
            sprintf(self::SEND_URL, str_replace('%40', '@', rawurlencode($this->from))),
            ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
            json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $timeout,
        );

        if ($result->statusCode >= 200 && $result->statusCode < 300) {
            return;
        }

        if ($result->statusCode === 401) {
            $this->token = null;
        }

        $detail = $this->errorCode($result);
        $text   = sprintf('Microsoft Graph sendMail answered HTTP %d%s.', $result->statusCode, $detail);
        if ($result->statusCode >= 500 || in_array($result->statusCode, self::RETRYABLE_STATUSES, true) || $result->statusCode < 200) {
            throw new DeliveryFailedException($text, true, $result->retryAfterSeconds);
        }

        throw DeliveryFailedException::permanent($text);
    }

    private function accessToken(float $timeout): string
    {
        $now = $this->clock->now();
        if ($this->token !== null && $this->tokenExpiresAt !== null && $now < $this->tokenExpiresAt) {
            return $this->token;
        }

        $secret = $this->secrets->get($this->clientSecret) ?? throw new DeliveryFailedException(sprintf('Secret "%s" is not set.', $this->clientSecret));

        $result = $this->post(
            sprintf(self::TOKEN_URL, rawurlencode($this->tenantId)),
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $secret,
                'scope' => self::SCOPE,
            ]),
            $timeout,
        );

        $json = json_decode($result->body, true);
        if ($result->statusCode === 200 && is_array($json) && is_string($json['access_token'] ?? null) && $json['access_token'] !== '') {
            $lifetime             = is_int($json['expires_in'] ?? null) ? $json['expires_in'] : 600;
            $this->token          = $json['access_token'];
            $this->tokenExpiresAt = $now->modify(sprintf('+%d seconds', max(0, $lifetime - self::TOKEN_SLACK)));

            return $this->token;
        }

        // A rejected sign-in (bad or expired secret, wrong tenant) is for an operator to fix, so it stays retryable.
        throw new DeliveryFailedException(sprintf('Microsoft sign-in answered HTTP %d%s.', $result->statusCode, $this->errorCode($result)), true, $result->retryAfterSeconds);
    }

    // Only Microsoft's short machine-readable code (for example invalid_client, ErrorAccessDenied), never free text.
    private function errorCode(HttpPostResult $result): string
    {
        $json = json_decode($result->body, true);
        if (!is_array($json)) {
            return '';
        }

        $code = $json['error'] ?? null;
        if (is_array($code)) {
            $code = $code['code'] ?? null;
        }

        return is_string($code) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $code) === 1 ? ' (' . $code . ')' : '';
    }

    /** @param string[] $headers whole "Name: value" lines */
    // Transport and egress failures are retryable; messages from the poster never include the URL.
    private function post(string $url, array $headers, string $body, float $timeout): HttpPostResult
    {
        try {
            return $this->poster->post($url, $headers, $body, $timeout);
        } catch (EgressPolicyException $egressPolicyException) {
            throw new DeliveryFailedException($egressPolicyException->getMessage());
        } catch (RuntimeException $runtimeException) {
            throw new DeliveryFailedException($runtimeException->getMessage());
        }
    }
}
