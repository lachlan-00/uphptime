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

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\Channel\SmtpChannel;
use Uphptime\Notification\Channel\SmtpChannelFactory;
use Uphptime\Notification\ChannelConfig;
use Uphptime\Notification\Smtp\SmtpStream;
use Uphptime\Notification\Smtp\SmtpStreamFactoryInterface;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Support\FakeClock;

final class SmtpChannelFactoryTest extends TestCase
{
    private const VALID = ['host' => 'smtp.example.com', 'from' => 'alerts@example.com', 'to' => ['ops@example.com']];

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidSettings(): array
    {
        $auth = ['auth' => 'plain', 'username' => 'robot', 'password_secret' => 'smtp_password'];

        return [
            'no host' => [array_diff_key(self::VALID, ['host' => 1])],
            'no from' => [array_diff_key(self::VALID, ['from' => 1])],
            'no to' => [array_diff_key(self::VALID, ['to' => 1])],
            'host with a slash' => [['host' => 'a/b'] + self::VALID],
            'host with a space' => [['host' => 'smtp example.com'] + self::VALID],
            'bad tls' => [['tls' => 'ssl'] + self::VALID],
            'bad auth' => [['auth' => 'cram-md5'] + self::VALID],
            'auth over no tls' => [['tls' => 'none'] + $auth + self::VALID],
            'auth without username' => [['auth' => 'plain', 'password_secret' => 'smtp_password'] + self::VALID],
            'auth without password secret' => [['auth' => 'plain', 'username' => 'robot'] + self::VALID],
            'bad password secret name' => [['password_secret' => 'Smtp Password'] + $auth + self::VALID],
            'username with a newline' => [['username' => "ro\nbot"] + $auth + self::VALID],
            'username without auth' => [['username' => 'robot'] + self::VALID],
            'password secret without auth' => [['password_secret' => 'smtp_password'] + self::VALID],
            'port zero' => [['port' => 0] + self::VALID],
            'port text' => [['port' => '587'] + self::VALID],
            'bad from' => [['from' => 'nope'] + self::VALID],
            'quoted from' => [['from' => '"a b"@example.com'] + self::VALID],
            'angle bracket recipient' => [['to' => ['<a@example.com>']] + self::VALID],
            'recipient with a newline' => [['to' => ["a@example.com\r\nBcc: x@example.com"]] + self::VALID],
            'too many recipients' => [['to' => array_fill(0, 21, 'a@example.com')] + self::VALID],
            'bad ehlo name' => [['ehlo_name' => 'node example'] + self::VALID],
            'zero timeout' => [['timeout_seconds' => 0] + self::VALID],
            'unknown setting' => [['secrt' => 'typo'] + self::VALID],
        ];
    }

    public function testAcceptsAFullAuthenticatedConfiguration(): void
    {
        $settings = ['tls' => 'tls', 'port' => 465, 'auth' => 'login', 'username' => 'robot@example.com', 'password_secret' => 'smtp_password', 'ehlo_name' => 'node.example.com', 'timeout_seconds' => 20, 'to' => 'ops@example.com'] + self::VALID;

        self::assertInstanceOf(SmtpChannel::class, $this->create($settings));
    }

    public function testAllowsUnencryptedWithoutAuthForALocalRelay(): void
    {
        self::assertInstanceOf(SmtpChannel::class, $this->create(['tls' => 'none', 'host' => '127.0.0.1'] + self::VALID));
    }

    public function testDefaultsAreStarttlsOnPort587WithoutAuth(): void
    {
        self::assertInstanceOf(SmtpChannel::class, $this->create(self::VALID));
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidSettings(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->create($settings);
    }

    public function testTypeIsSmtp(): void
    {
        self::assertSame('smtp', $this->factory()->type());
    }

    /** @param array<string, mixed> $settings */
    private function create(array $settings): object
    {
        return $this->factory()->create(ChannelConfig::fromArray('mail', ['type' => 'smtp', ...$settings]));
    }

    private function factory(): SmtpChannelFactory
    {
        $streams = new class implements SmtpStreamFactoryInterface {
            public function open(string $host, int $port, bool $implicitTls, float $timeoutSeconds): SmtpStream
            {
                throw new \LogicException('not used');
            }
        };

        return new SmtpChannelFactory(new SecretStore(sys_get_temp_dir() . '/uphptime-no-secrets.json', new AtomicWriter(), static fn(string $name): false => false), $streams, new FakeClock('2026-01-01T00:00:00+00:00'));
    }
}
