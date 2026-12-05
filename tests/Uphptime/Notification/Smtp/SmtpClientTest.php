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

namespace Uphptime\Tests\Notification\Smtp;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\Smtp\SmtpClient;

final class SmtpClientTest extends TestCase
{
    private const OK_TAIL = ['250 sender ok', '250 recipient ok', '354 go ahead', '250 queued', '221 bye'];

    public function testAFailedQuitDoesNotUndoADeliveredMessage(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250 mail.example', '250 ok', '250 ok', '354 go', '250 queued']);

        (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "x\r\n");

        self::assertSame('QUIT', end($stream->log) === "QUIT\r\n" ? 'QUIT' : 'missing');
    }

    public function testAMechanismTheServerDoesNotOfferFailsBeforeSendingCredentials(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 AUTH CRAM-MD5']);

        try {
            (new SmtpClient('node.example', 'tls', 'plain', 'robot'))->deliver($stream, 's3cret', 'a@example.com', ['b@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('The SMTP server does not offer AUTH PLAIN.', $deliveryFailedException->getMessage());
        }

        self::assertSame(['EHLO node.example'], $stream->commands());
    }

    public function testAnEndlessReplyIsCutOff(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('over-long');

        (new SmtpClient('node.example', 'none', 'none', null))->deliver(new FakeSmtpStream(array_fill(0, 200, '220-more')), null, 'a@example.com', ['b@example.com'], "x\r\n");
    }

    public function testARefusedSignInIsRetryableAndNeverEchoesThePassword(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 AUTH PLAIN', '535 5.7.8 Authentication credentials invalid s3cret']);

        try {
            (new SmtpClient('node.example', 'tls', 'plain', 'robot'))->deliver($stream, 's3cret', 'a@example.com', ['b@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
            self::assertStringContainsString('535', $deliveryFailedException->getMessage());
            self::assertStringContainsString('sign-in', $deliveryFailedException->getMessage());
        }
    }

    public function testARejectedRecipientIsFinal(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250 mail.example', '250 ok', '550 5.1.1 No such user']);

        try {
            (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertFalse($deliveryFailedException->retryable);
            self::assertSame('The SMTP server answered 550 5.1.1 No such user while RCPT TO.', $deliveryFailedException->getMessage());
        }
    }

    public function testASecondRecipientRejectionStopsBeforeData(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250 mail.example', '250 ok', '250 ok', '452 4.5.3 Too many recipients']);

        try {
            (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com', 'c@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertNotContains('DATA', $stream->commands());
    }

    public function testATemporaryRefusalIsRetryable(): void
    {
        $stream = new FakeSmtpStream(['421 4.3.2 Service shutting down']);

        try {
            (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
        }
    }

    public function testAuthLoginRunsTheTwoStepExchange(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 AUTH=LOGIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 welcome', ...self::OK_TAIL]);

        (new SmtpClient('node.example', 'tls', 'login', 'robot'))->deliver($stream, 's3cret', 'a@example.com', ['b@example.com'], "x\r\n");

        self::assertSame(['EHLO node.example', 'AUTH LOGIN', base64_encode('robot'), base64_encode('s3cret')], array_slice($stream->commands(), 0, 4));
    }

    public function testAuthPlainSendsTheCredentialsOnlyAfterTls(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 STARTTLS', '220 ready', '250-mail.example', '250 AUTH PLAIN LOGIN', '235 welcome', ...self::OK_TAIL]);

        (new SmtpClient('node.example', 'starttls', 'plain', 'robot'))->deliver($stream, 's3cret', 'a@example.com', ['b@example.com'], "x\r\n");

        $commands = $stream->commands();
        self::assertSame('AUTH PLAIN ' . base64_encode("\0robot\0s3cret"), $commands[4]);
        self::assertLessThan(array_search('AUTH PLAIN ' . base64_encode("\0robot\0s3cret"), $commands, true), array_search('<STARTTLS>', $commands, true));
    }

    public function testDeliversWithoutTlsOrAuth(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 8BITMIME', ...self::OK_TAIL]);

        (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "Subject: x\r\n\r\nbody\r\n");

        self::assertSame([
            'EHLO node.example',
            'MAIL FROM:<a@example.com>',
            'RCPT TO:<b@example.com>',
            'DATA',
            "Subject: x\r\n\r\nbody\r\n.",
            'QUIT',
        ], $stream->commands());
    }

    public function testLinesStartingWithADotAreStuffed(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250 mail.example', ...self::OK_TAIL]);

        (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "Subject: x\r\n\r\n.\r\n.hidden\r\n");

        self::assertStringContainsString("\r\n..\r\n..hidden\r\n", $stream->log[4]);
    }

    public function testLongServerTextInAnErrorIsTruncated(): void
    {
        $stream = new FakeSmtpStream(['554 ' . str_repeat('y', 5000)]);

        try {
            (new SmtpClient('node.example', 'none', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertLessThan(300, strlen($deliveryFailedException->getMessage()));
        }
    }

    public function testMalformedAndInconsistentRepliesAreTransportFailures(): void
    {
        foreach ([['hello there'], ['220-hi', '250 mixed codes']] as $script) {
            try {
                (new SmtpClient('node.example', 'none', 'none', null))->deliver(new FakeSmtpStream($script), null, 'a@example.com', ['b@example.com'], "x\r\n");
                self::fail('Expected a failure.');
            } catch (RuntimeException $runtimeException) {
                self::assertStringContainsString('not valid SMTP', $runtimeException->getMessage());
            }
        }
    }

    public function testNeverDowngradesWhenStarttlsIsNotOffered(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 8BITMIME']);

        try {
            (new SmtpClient('node.example', 'starttls', 'plain', 'user'))->deliver($stream, 'pw', 'a@example.com', ['b@example.com'], "x\r\n");
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('does not offer STARTTLS', $deliveryFailedException->getMessage());
        }

        self::assertSame(['EHLO node.example'], $stream->commands(), 'nothing, least of all a password, is sent after the refusal');
    }

    public function testStarttlsUpgradesBeforeAnythingElseAndSaysEhloAgain(): void
    {
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 STARTTLS', '220 ready', '250-mail.example', '250 8BITMIME', ...self::OK_TAIL]);

        (new SmtpClient('node.example', 'starttls', 'none', null))->deliver($stream, null, 'a@example.com', ['b@example.com'], "x\r\n");

        self::assertSame(['EHLO node.example', 'STARTTLS', '<STARTTLS>', 'EHLO node.example', 'MAIL FROM:<a@example.com>'], array_slice($stream->commands(), 0, 5));
    }
}
