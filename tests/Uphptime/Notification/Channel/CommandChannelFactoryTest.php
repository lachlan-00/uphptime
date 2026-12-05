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
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\Channel\CommandChannel;
use Uphptime\Notification\Channel\CommandChannelFactory;
use Uphptime\Notification\ChannelConfig;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;

final class CommandChannelFactoryTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidSettings(): array
    {
        return [
            'no command' => [[]],
            'command not a list' => [['command' => '/usr/bin/alert']],
            'command as an object' => [['command' => ['run' => '/usr/bin/alert']]],
            'empty command' => [['command' => []]],
            'relative executable' => [['command' => ['alert.sh']]],
            'executable looked up in PATH' => [['command' => ['alert', '--now']]],
            'non-string argument' => [['command' => ['/usr/bin/alert', 5]]],
            'empty argument' => [['command' => ['/usr/bin/alert', '']]],
            'NUL in an argument' => [['command' => ["/usr/bin/alert", "a\0b"]]],
            'unknown setting' => [['command' => ['/usr/bin/alert'], 'comand' => 'typo']],
            'zero timeout' => [['command' => ['/usr/bin/alert'], 'timeout_seconds' => 0]],
            'huge timeout' => [['command' => ['/usr/bin/alert'], 'timeout_seconds' => 301]],
            'text timeout' => [['command' => ['/usr/bin/alert'], 'timeout_seconds' => '5']],
            'secret_env as a list' => [['command' => ['/usr/bin/alert'], 'secret_env' => ['alert_token']]],
            'lower case variable' => [['command' => ['/usr/bin/alert'], 'secret_env' => ['token' => 'alert_token']]],
            'reserved variable prefix' => [['command' => ['/usr/bin/alert'], 'secret_env' => ['UPHPTIME_KIND' => 'alert_token']]],
            'bad secret name' => [['command' => ['/usr/bin/alert'], 'secret_env' => ['TOKEN' => 'Alert-Token']]],
            'secret name not a string' => [['command' => ['/usr/bin/alert'], 'secret_env' => ['TOKEN' => 5]]],
        ];
    }

    public function testAcceptsWindowsStyleAbsolutePaths(): void
    {
        $config = ChannelConfig::fromArray('oncall', ['type' => 'command', 'command' => ['C:\\Tools\\alert.exe']]);

        self::assertInstanceOf(CommandChannel::class, $this->factory()->create($config));
    }

    public function testBuildsAChannelFromValidSettings(): void
    {
        $config = ChannelConfig::fromArray('oncall', ['type' => 'command', 'command' => ['/usr/local/bin/alert', '--fast'], 'timeout_seconds' => 5, 'secret_env' => ['ALERT_TOKEN' => 'alert_token']]);

        self::assertInstanceOf(CommandChannel::class, $this->factory()->create($config));
        self::assertSame('command', $this->factory()->type());
    }

    /**
     * @param array<string, mixed> $settings
     * @dataProvider invalidSettings
     */
    public function testRejectsInvalidSettings(array $settings): void
    {
        $config = ChannelConfig::fromArray('oncall', ['type' => 'command', ...$settings]);

        $this->expectException(InvalidArgumentException::class);

        $this->factory()->create($config);
    }

    public function testTheRegistryReportsABadCommandChannelWhenItIsUsedNotWhenItIsLoaded(): void
    {
        $registry = new ChannelRegistry(['oncall' => ['type' => 'command', 'command' => ['alert.sh']]], [$this->factory()]);

        self::assertSame([], $registry->errors());
        self::assertArrayHasKey('oncall', $registry->configs());

        try {
            $registry->channel('oncall');
            self::fail('Expected the settings to be rejected.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('absolute path', $invalidArgumentException->getMessage());
        }
    }

    private function factory(): CommandChannelFactory
    {
        return new CommandChannelFactory(new SecretStore(sys_get_temp_dir() . '/uphptime-no-such-secrets.json', new AtomicWriter(), static fn(string $name): false => false));
    }
}
