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
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\EventText;

/**
 * The client side of one SMTP conversation: greeting, EHLO, optional STARTTLS (never downgraded: if the server does
 * not offer it the delivery fails before anything private is sent), optional AUTH PLAIN or LOGIN, then the envelope
 * and the message. 4xx replies are retryable and 5xx final, except during sign-in, where a refusal is something an
 * operator can fix. The password is only ever written to the stream, never into an error.
 */
final class SmtpClient
{
    private const MAX_REPLY_LINES = 100;

    private const MAX_REPLY_TEXT = 200;

    public function __construct(
        private readonly string $ehloName,
        private readonly string $tls,
        private readonly string $auth,
        private readonly ?string $username,
    ) {}

    /**
     * @param string[] $to
     * @param string $data the whole message, with CRLF line endings and no terminating dot
     * @throws DeliveryFailedException
     * @throws RuntimeException on a transport failure
     */
    public function deliver(SmtpStream $stream, ?string $password, string $from, array $to, string $data): void
    {
        $this->expect($this->reply($stream), [220], 'connecting');

        $capabilities = $this->ehlo($stream);

        if ($this->tls === 'starttls') {
            if (!in_array('STARTTLS', $capabilities, true)) {
                throw new DeliveryFailedException('The SMTP server does not offer STARTTLS, and tls is set to starttls.');
            }

            $this->command($stream, 'STARTTLS', [220], 'STARTTLS');
            $stream->startTls();
            $capabilities = $this->ehlo($stream);
        }

        if ($this->auth !== 'none') {
            $this->authenticate($stream, $capabilities, (string) $this->username, (string) $password);
        }

        $this->command($stream, 'MAIL FROM:<' . $from . '>', [250], 'MAIL FROM');
        foreach ($to as $address) {
            $this->command($stream, 'RCPT TO:<' . $address . '>', [250, 251], 'RCPT TO');
        }

        $this->command($stream, 'DATA', [354], 'DATA');
        // Dot-stuffing: a line that starts with a dot would otherwise end the message early.
        $data = str_ends_with($data, "\r\n") ? $data : $data . "\r\n";
        $stream->write(preg_replace('/^\./m', '..', $data) . ".\r\n");
        $this->expect($this->reply($stream), [250], 'sending the message');

        try {
            $this->command($stream, 'QUIT', [221], 'QUIT');
        } catch (DeliveryFailedException|RuntimeException) {
            // The message is already accepted; a rude goodbye changes nothing.
        }
    }

    /** @param string[] $capabilities */
    private function authenticate(SmtpStream $stream, array $capabilities, string $username, string $password): void
    {
        $mechanism = strtoupper($this->auth);
        $offered   = false;
        foreach ($capabilities as $capability) {
            if (preg_match('/^AUTH[ =](.*)$/D', $capability, $matches) === 1 && in_array($mechanism, preg_split('/[ =]+/', $matches[1]) ?: [], true)) {
                $offered = true;
            }
        }

        if (!$offered) {
            throw new DeliveryFailedException(sprintf('The SMTP server does not offer AUTH %s.', $mechanism));
        }

        if ($mechanism === 'PLAIN') {
            $this->command($stream, 'AUTH PLAIN ' . base64_encode("\0" . $username . "\0" . $password), [235], 'sign-in', true);

            return;
        }

        $this->command($stream, 'AUTH LOGIN', [334], 'sign-in', true);
        $this->command($stream, base64_encode($username), [334], 'sign-in', true);
        $this->command($stream, base64_encode($password), [235], 'sign-in', true);
    }

    /** @param int[] $accepted */
    private function command(SmtpStream $stream, string $line, array $accepted, string $during, bool $signIn = false): SmtpReply
    {
        $stream->write($line . "\r\n");

        return $this->expect($this->reply($stream), $accepted, $during, $signIn);
    }

    /** @return string[] */
    private function ehlo(SmtpStream $stream): array
    {
        $stream->write('EHLO ' . $this->ehloName . "\r\n");

        return $this->expect($this->reply($stream), [250], 'EHLO')->capabilities();
    }

    /** @param int[] $accepted */
    private function expect(SmtpReply $reply, array $accepted, string $during, bool $signIn = false): SmtpReply
    {
        if (in_array($reply->code, $accepted, true)) {
            return $reply;
        }

        $text = EventText::clean($reply->text());
        if (mb_strlen($text) > self::MAX_REPLY_TEXT) {
            $text = mb_substr($text, 0, self::MAX_REPLY_TEXT - 1) . '…';
        }

        $message = sprintf('The SMTP server answered %d%s while %s.', $reply->code, $text === '' ? '' : ' ' . $text, $during);
        if ($signIn || $reply->code < 500 || $reply->code >= 600) {
            throw new DeliveryFailedException($message);
        }

        throw DeliveryFailedException::permanent($message);
    }

    private function reply(SmtpStream $stream): SmtpReply
    {
        $lines = [];
        $code  = 0;
        for ($count = 0; $count < self::MAX_REPLY_LINES; ++$count) {
            $line = $stream->readLine();
            if (preg_match('/^(\d{3})([ -]?)(.*)$/Ds', $line, $matches) !== 1) {
                throw new RuntimeException('The SMTP server sent a reply that is not valid SMTP.');
            }

            if ($count > 0 && (int) $matches[1] !== $code) {
                throw new RuntimeException('The SMTP server sent a reply that is not valid SMTP.');
            }

            $code    = (int) $matches[1];
            $lines[] = $matches[3];
            if ($matches[2] !== '-') {
                return new SmtpReply($code, $lines);
            }
        }

        throw new RuntimeException('The SMTP server sent an over-long reply.');
    }
}
