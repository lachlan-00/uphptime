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
use Uphptime\Notification\Channel\WebhookChannel;
use Uphptime\Notification\Channel\WebhookChannelFactory;
use Uphptime\Notification\ChannelConfig;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Notification\Http\FakeHttpPoster;
use Uphptime\Tests\Support\FakeClock;

final class WebhookChannelFactoryTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidSettings(): array
    {
        return [
            'neither url nor url_secret' => [[]],
            'both url and url_secret' => [['url' => 'https://hooks.example.com/x', 'url_secret' => 'flow_url']],
            'url not a string' => [['url' => 5]],
            'relative url' => [['url' => '/hook']],
            'plain http url' => [['url' => 'http://hooks.example.com/x']],
            'ftp url' => [['url' => 'ftp://hooks.example.com/x']],
            'url with credentials' => [['url' => 'https://user:pass@hooks.example.com/x']],
            'url with a space' => [['url' => 'https://hooks.example.com/a b']],
            'bad url_secret name' => [['url_secret' => 'Flow-Url']],
            'url_secret not a string' => [['url_secret' => 5]],
            'bad signing_secret name' => [['url' => 'https://hooks.example.com/x', 'signing_secret' => 'Signing Secret']],
            'allow_http not a boolean' => [['url' => 'https://hooks.example.com/x', 'allow_http' => 'yes']],
            'zero timeout' => [['url' => 'https://hooks.example.com/x', 'timeout_seconds' => 0]],
            'huge timeout' => [['url' => 'https://hooks.example.com/x', 'timeout_seconds' => 301]],
            'text timeout' => [['url' => 'https://hooks.example.com/x', 'timeout_seconds' => '5']],
            'unknown format' => [['url' => 'https://hooks.example.com/x', 'format' => 'discord']],
            'format not a string' => [['url' => 'https://hooks.example.com/x', 'format' => 5]],
            'unknown setting' => [['url' => 'https://hooks.example.com/x', 'secrt' => 'typo']],
        ];
    }

    public function testAnErrorNamesTheProblemWithoutQuotingTheUrl(): void
    {
        $config = ChannelConfig::fromArray('oncall', ['type' => 'webhook', 'url' => 'http://hooks.example.com/x?sig=TOP-SECRET-TOKEN']);

        try {
            $this->factory()->create($config);
            self::fail('Expected the url to be rejected.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('must use https', $invalidArgumentException->getMessage());
            self::assertStringNotContainsString('TOP-SECRET-TOKEN', $invalidArgumentException->getMessage());
        }
    }

    public function testBuildsAChannelFromAUrl(): void
    {
        $config = ChannelConfig::fromArray('oncall', ['type' => 'webhook', 'url' => 'https://hooks.example.com/x', 'signing_secret' => 'hook_signing', 'timeout_seconds' => 5]);

        self::assertInstanceOf(WebhookChannel::class, $this->factory()->create($config));
        self::assertSame('webhook', $this->factory()->type());
    }

    public function testBuildsAChannelFromAUrlSecret(): void
    {
        $config = ChannelConfig::fromArray('flow', ['type' => 'webhook', 'url_secret' => 'flow_url']);

        self::assertInstanceOf(WebhookChannel::class, $this->factory()->create($config));
    }

    public function testPlainHttpIsAcceptedWhenAllowed(): void
    {
        $config = ChannelConfig::fromArray('internal', ['type' => 'webhook', 'url' => 'http://hooks.internal/x', 'allow_http' => true]);

        self::assertInstanceOf(WebhookChannel::class, $this->factory()->create($config));
    }

    /**
     * @param array<string, mixed> $settings
     * @dataProvider invalidSettings
     */
    public function testRejectsInvalidSettings(array $settings): void
    {
        $config = ChannelConfig::fromArray('oncall', ['type' => 'webhook', ...$settings]);

        $this->expectException(InvalidArgumentException::class);

        $this->factory()->create($config);
    }

    public function testTheRegistryKnowsTheWebhookType(): void
    {
        $registry = new ChannelRegistry(['oncall' => ['type' => 'webhook', 'url' => 'https://hooks.example.com/x']], [$this->factory()]);

        self::assertSame([], $registry->errors());
        self::assertInstanceOf(WebhookChannel::class, $registry->channel('oncall'));
    }

    private function factory(): WebhookChannelFactory
    {
        return new WebhookChannelFactory(new SecretStore(sys_get_temp_dir() . '/uphptime-no-such-secrets.json', new AtomicWriter(), static fn(string $name): false => false), new FakeHttpPoster(), new FakeClock());
    }
}
