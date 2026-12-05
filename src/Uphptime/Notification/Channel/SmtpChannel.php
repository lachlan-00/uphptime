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
use Uphptime\Notification\EventText;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Notification\Smtp\SmtpClient;
use Uphptime\Notification\Smtp\SmtpStreamFactoryInterface;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\ClockInterface;

/**
 * Sends a plain-text email through an SMTP server. The message is UTF-8 and base64-encoded, so nothing in a site name
 * or check error can add a header or end the message early; the subject is flattened and encoded the same way.
 * Not suitable for Exchange Online, which is retiring basic SMTP AUTH: use the graph_mail channel there.
 */
final class SmtpChannel implements ChannelInterface
{
    /** @param string[] $to */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $tls,
        private readonly string $auth,
        private readonly ?string $username,
        private readonly ?string $passwordSecret,
        private readonly string $from,
        private readonly array $to,
        private readonly string $ehloName,
        private readonly ?int $timeoutCapSeconds,
        private readonly SecretStore $secrets,
        private readonly SmtpStreamFactoryInterface $streams,
        private readonly ClockInterface $clock,
    ) {}

    // RFC 2047 encoded-words of at most 45 bytes each (so the 75-character limit holds), one per folded line.
    private static function encodeHeader(string $text): string
    {
        if (preg_match('/^[\x20-\x7E]*$/D', $text) === 1) {
            return $text;
        }

        $words = [];
        $chunk = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            if (strlen($chunk) + strlen($character) > 45) {
                $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
                $chunk   = '';
            }

            $chunk .= $character;
        }

        $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';

        return implode("\r\n ", $words);
    }

    public function send(NotificationEvent $event, int $timeoutSeconds): void
    {
        $timeout  = max(1, $this->timeoutCapSeconds === null ? $timeoutSeconds : min($timeoutSeconds, $this->timeoutCapSeconds));
        $password = null;
        if ($this->passwordSecret !== null) {
            $password = $this->secrets->get($this->passwordSecret) ?? throw new DeliveryFailedException(sprintf('Secret "%s" is not set.', $this->passwordSecret));
        }

        $client = new SmtpClient($this->ehloName, $this->tls, $this->auth, $this->username);
        $stream = null;

        try {
            $stream = $this->streams->open($this->host, $this->port, $this->tls === 'tls', (float) $timeout);
            $client->deliver($stream, $password, $this->from, $this->to, $this->message($event));
        } catch (EgressPolicyException $egressPolicyException) {
            throw new DeliveryFailedException($egressPolicyException->getMessage());
        } catch (RuntimeException $runtimeException) {
            throw new DeliveryFailedException($runtimeException->getMessage());
        } finally {
            $stream?->close();
        }
    }

    private function message(NotificationEvent $event): string
    {
        $domain  = substr($this->from, (int) strrpos($this->from, '@') + 1);
        $subject = '[uPHPtime] ' . EventText::clean(EventText::title($event));
        $body    = implode("\n", EventText::details($event)) . "\n";

        $headers = [
            'Date: ' . $this->clock->now()->format('r'),
            'From: <' . $this->from . '>',
            'To: ' . implode(', ', array_map(static fn(string $address): string => '<' . $address . '>', $this->to)),
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
            'X-Uphptime-Event-Id: ' . $event->id,
        ];

        return implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
    }
}
