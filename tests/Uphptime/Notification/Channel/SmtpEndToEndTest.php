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
use Uphptime\Notification\Channel\SmtpChannel;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Notification\Smtp\SafeSmtpStreamFactory;
use Uphptime\Pinger\BlockedRanges;
use Uphptime\Pinger\DefaultEgressPolicy;
use Uphptime\Pinger\PhpDnsResolver;
use Uphptime\Pinger\PreferredIpSelector;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Support\FakeClock;
use Uphptime\Tests\Support\FakeNetworkStack;

// The real socket layer against a tiny SMTP server in a child process (plain, STARTTLS with a self-signed certificate, or silent).
final class SmtpEndToEndTest extends TestCase
{
    private string $directory;

    /** @var resource|null */
    private $process;

    private static function serverScript(): string
    {
        return <<<'PHP_WRAP'
            <?php
            [, $port, $out, $mode, $pem] = $argv;
            $context = stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]);
            $server = stream_socket_server('tcp://127.0.0.1:' . $port, $errorNumber, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
            $end = time() + 30;
            while (time() < $end) {
                $connection = @stream_socket_accept($server, 1);
                if ($connection === false) {
                    continue;
                }
                if ($mode === 'silent') {
                    sleep(5);
                    continue;
                }
                fwrite($connection, "220 test ESMTP\r\n");
                $secure = false;
                while (($line = fgets($connection)) !== false) {
                    $command = strtoupper(substr($line, 0, 4));
                    if ($command === 'EHLO') {
                        fwrite($connection, $mode === 'starttls' && !$secure ? "250-test\r\n250 STARTTLS\r\n" : "250 test\r\n");
                    } elseif ($command === 'STAR') {
                        fwrite($connection, "220 go ahead\r\n");
                        if (!@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
                            break;
                        }
                        $secure = true;
                    } elseif ($command === 'MAIL' || $command === 'RCPT') {
                        file_put_contents($out, $line, FILE_APPEND);
                        fwrite($connection, "250 ok\r\n");
                    } elseif ($command === 'DATA') {
                        fwrite($connection, "354 go\r\n");
                        while (($data = fgets($connection)) !== false && $data !== ".\r\n") {
                            file_put_contents($out, $data, FILE_APPEND);
                        }
                        fwrite($connection, "250 queued\r\n");
                    } elseif ($command === 'QUIT') {
                        fwrite($connection, "221 bye\r\n");
                        break;
                    }
                }
                fclose($connection);
            }
            PHP_WRAP;
    }

    public function testALoopbackRelayIsRefusedUnlessTheEgressPolicyAllowsIt(): void
    {
        $port = $this->startServer('plain');

        try {
            $this->channel($port, allowLoopback: false)->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('egress_allowed_ranges', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertFileDoesNotExist($this->directory . '/mail.log');
    }

    public function testARefusedConnectionIsRetryable(): void
    {
        try {
            $this->channel(random_int(40000, 45000), allowLoopback: true)->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('Could not connect', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }
    }

    public function testASilentServerTimesOutWithinTheBudget(): void
    {
        $port    = $this->startServer('silent');
        $started = microtime(true);

        try {
            $this->channel($port, allowLoopback: true, timeoutCap: 1)->send($this->event(), 10);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertLessThan(4.0, microtime(true) - $started);
    }

    public function testDeliversOverARealSocket(): void
    {
        $port = $this->startServer('plain');

        $this->channel($port, allowLoopback: true)->send($this->event(), 5);

        $received = (string) file_get_contents($this->directory . '/mail.log');
        self::assertStringContainsString('RCPT TO:<ops@example.com>', $received);
        self::assertStringContainsString('Subject: [uPHPtime] DOWN: Shop (prod)', $received);
        self::assertStringContainsString('Content-Transfer-Encoding: base64', $received);
    }

    public function testStarttlsRefusesAnUntrustedCertificateAndSendsNothing(): void
    {
        $port = $this->startServer('starttls');

        try {
            $this->channel($port, allowLoopback: true, tls: 'starttls')->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('TLS handshake', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertFileDoesNotExist($this->directory . '/mail.log', 'no envelope or message after a failed handshake');
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-smtpe2e-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function channel(int $port, bool $allowLoopback, string $tls = 'none', ?int $timeoutCap = null): SmtpChannel
    {
        $policy  = new DefaultEgressPolicy(BlockedRanges::defaults(), $allowLoopback ? ['127.0.0.0/8'] : [], [], []);
        $streams = new SafeSmtpStreamFactory(new PhpDnsResolver(), $policy, new PreferredIpSelector(new FakeNetworkStack(false)));
        $secrets = new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);

        return new SmtpChannel('127.0.0.1', $port, $tls, 'none', null, null, 'alerts@example.com', ['ops@example.com'], 'node.example', $timeoutCap, $secrets, $streams, new FakeClock('2026-01-01T00:00:00+00:00'));
    }

    private function event(): NotificationEvent
    {
        return new NotificationEvent(42, EventKind::Down, 'site-a', 'Shop', ['prod'], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self');
    }

    private function makeCertificate(string $path): bool
    {
        $key = @openssl_pkey_new(['private_key_bits' => 2048]);
        if ($key === false) {
            return false;
        }

        $csr = @openssl_csr_new(['commonName' => 'localhost'], $key);
        if ($csr === false) {
            return false;
        }

        $certificate = @openssl_csr_sign($csr, null, $key, 1);
        if ($certificate === false) {
            return false;
        }

        @openssl_x509_export($certificate, $certificatePem);
        @openssl_pkey_export($key, $keyPem);

        return file_put_contents($path, $certificatePem . $keyPem) !== false;
    }

    private function startServer(string $mode): int
    {
        $port = random_int(20000, 39000);
        file_put_contents($this->directory . '/server.php', self::serverScript());

        if ($mode === 'starttls' && !$this->makeCertificate($this->directory . '/cert.pem')) {
            self::markTestSkipped('Cannot generate a test certificate with this OpenSSL setup.');
        }

        $process = proc_open([PHP_BINARY, $this->directory . '/server.php', (string) $port, $this->directory . '/mail.log', $mode, $this->directory . '/cert.pem'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->directory);
        self::assertIsResource($process);
        $this->process = $process;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorMessage, 0.2);
            if ($socket !== false) {
                fclose($socket);

                // The readiness probe is itself a connection; the server treats an immediate close as nothing.
                return $port;
            }

            usleep(50_000);
        }

        self::fail('The test SMTP server did not start.');
    }
}
