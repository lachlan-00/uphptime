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

namespace Uphptime\Tests\Notification\Channel;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Uphptime\Notification\Channel\SmtpChannel;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Notification\Smtp\SmtpStream;
use Uphptime\Notification\Smtp\SmtpStreamFactoryInterface;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Notification\Smtp\FakeSmtpStream;
use Uphptime\Tests\Support\FakeClock;

final class SmtpChannelTest extends TestCase
{
    private const SCRIPT = ['220 hi', '250 mail.example', '250 ok', '250 ok', '250 ok', '354 go', '250 queued', '221 bye'];

    private string $directory;

    public function testAMissingPasswordSecretFailsWithoutConnecting(): void
    {
        $factory = new class implements SmtpStreamFactoryInterface {
            public int $opened = 0;

            public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream
            {
                ++$this->opened;

                throw new RuntimeException('should not connect');
            }
        };

        try {
            $this->channelWith($factory, tls: 'tls', auth: 'plain', username: 'robot', passwordSecret: 'smtp_password')->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('Secret "smtp_password" is not set.', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertSame(0, $factory->opened);
    }

    public function testANonAsciiSubjectIsEncodedWordEncodedAndFolded(): void
    {
        $stream = new FakeSmtpStream(self::SCRIPT);
        $event  = new NotificationEvent(42, EventKind::Down, 'a', str_repeat('Café ', 30), [], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, null, 'self');

        $this->channel($stream)->send($event, 5);

        preg_match('/Subject: (.*?)\r\n(?=[A-Z])/s', $stream->log[5], $matches);
        $lines = explode("\r\n ", $matches[1]);
        self::assertGreaterThan(1, count($lines));
        $decoded = '';
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(75, strlen($line));
            self::assertSame(1, preg_match('/^=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=$/D', $line, $word));
            $decoded .= base64_decode($word[1], true);
        }

        self::assertStringStartsWith('[uPHPtime] DOWN: Café Café', $decoded);
    }

    public function testASiteNameCannotInjectHeadersOrEndTheMessage(): void
    {
        $stream = new FakeSmtpStream(self::SCRIPT);
        $event  = new NotificationEvent(42, EventKind::Down, 'a', "Shop\r\nBcc: attacker@example.com\r\n.\r\nQUIT", [], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, "x\r\n.\r\nQUIT", 'self');

        $this->channel($stream)->send($event, 5);

        [$head] = explode("\r\n\r\n", $stream->log[5], 2);
        self::assertStringNotContainsString("\r\nBcc:", $head);
        self::assertSame(1, substr_count($head, "\r\nSubject:") + (int) str_starts_with($head, 'Subject:'));
        self::assertStringNotContainsString("\r\n.\r\n", substr($stream->log[5], 0, -5), 'no bare dot line before the terminator');
    }

    public function testATransportFailureMidConversationClosesTheStream(): void
    {
        $stream = new FakeSmtpStream(['220 hi']);

        try {
            $this->channel($stream)->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertTrue($stream->closed);
    }

    public function testConnectionAndEgressFailuresAreRetryableAndTheStreamIsClosed(): void
    {
        foreach ([new RuntimeException('Could not connect.'), new EgressPolicyException('blocked')] as $failure) {
            $factory = new class ($failure) implements SmtpStreamFactoryInterface {
                public function __construct(private readonly \Throwable $failure) {}

                public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream
                {
                    throw $this->failure;
                }
            };

            try {
                $this->channelWith($factory)->send($this->event(), 5);
                self::fail('Expected a failure.');
            } catch (DeliveryFailedException $deliveryFailedException) {
                self::assertTrue($deliveryFailedException->retryable);
            }
        }
    }

    public function testSendsAWellFormedPlainTextMessage(): void
    {
        $stream = new FakeSmtpStream(self::SCRIPT);

        $this->channel($stream)->send($this->event(), 5);

        self::assertTrue($stream->closed);
        $data          = $stream->log[5];
        [$head, $body] = explode("\r\n\r\n", substr($data, 0, -3), 2);

        self::assertStringContainsString("From: <alerts@example.com>\r\n", $head);
        self::assertStringContainsString("To: <ops@example.com>, <oncall@example.com>\r\n", $head);
        self::assertStringContainsString("Subject: [uPHPtime] DOWN: Shop (prod)\r\n", $head);
        self::assertStringContainsString("Date: Thu, 01 Jan 2026 00:00:00 +0000\r\n", $head);
        self::assertMatchesRegularExpression('/\r\nMessage-ID: <[0-9a-f]{24}@example\.com>\r\n/', $head);
        self::assertStringContainsString("Content-Type: text/plain; charset=UTF-8\r\n", $head);
        self::assertStringContainsString('Reason: http_503', (string) base64_decode(str_replace("\r\n", '', $body), true));
        self::assertSame(['RCPT TO:<ops@example.com>', 'RCPT TO:<oncall@example.com>'], array_slice($stream->commands(), 2, 2));
    }

    public function testSignsInWithThePasswordFromTheSecretsFile(): void
    {
        $this->writeSecrets(['smtp_password' => 's3cret']);
        $stream = new FakeSmtpStream(['220 hi', '250-mail.example', '250 AUTH PLAIN', '235 ok', '250 ok', '250 ok', '250 ok', '354 go', '250 queued', '221 bye']);

        $this->channel($stream, tls: 'tls', auth: 'plain', username: 'robot', passwordSecret: 'smtp_password')->send($this->event(), 5);

        self::assertContains('AUTH PLAIN ' . base64_encode("\0robot\0s3cret"), $stream->commands());
    }

    public function testThePortTlsModeAndTimeoutReachTheStreamFactory(): void
    {
        $factory = new class implements SmtpStreamFactoryInterface {
            /** @var list<array{string, int, bool, float}> */
            public array $opened = [];

            public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream
            {
                $this->opened[] = [$host, $port, $implicitTls, $timeoutSeconds];

                return new FakeSmtpStream(['220 hi', '250 mail.example', '250 ok', '250 ok', '250 ok', '354 go', '250 queued', '221 bye']);
            }
        };

        $this->channelWith($factory, port: 465, tls: 'tls', timeoutCap: 3)->send($this->event(), 10);

        self::assertSame([['smtp.example.com', 465, true, 3.0]], $factory->opened);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-smtp-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function channel(FakeSmtpStream $stream, string $tls = 'none', string $auth = 'none', ?string $username = null, ?string $passwordSecret = null): SmtpChannel
    {
        $factory = new class ($stream) implements SmtpStreamFactoryInterface {
            public function __construct(private readonly FakeSmtpStream $stream) {}

            public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream
            {
                return $this->stream;
            }
        };

        return $this->channelWith($factory, 25, $tls, $auth, $username, $passwordSecret);
    }

    private function channelWith(SmtpStreamFactoryInterface $factory, int $port = 25, string $tls = 'none', string $auth = 'none', ?string $username = null, ?string $passwordSecret = null, ?int $timeoutCap = null): SmtpChannel
    {
        $secrets = new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);

        return new SmtpChannel('smtp.example.com', $port, $tls, $auth, $username, $passwordSecret, 'alerts@example.com', ['ops@example.com', 'oncall@example.com'], 'node.example', $timeoutCap, $secrets, $factory, new FakeClock('2026-01-01T00:00:00+00:00'));
    }

    private function event(): NotificationEvent
    {
        return new NotificationEvent(42, EventKind::Down, 'site-a', 'Shop', ['prod'], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self');
    }

    /** @param array<string, string> $values */
    private function writeSecrets(array $values): void
    {
        file_put_contents($this->directory . '/secrets.json', json_encode($values, JSON_THROW_ON_ERROR));
        chmod($this->directory . '/secrets.json', 0600);
    }
}
