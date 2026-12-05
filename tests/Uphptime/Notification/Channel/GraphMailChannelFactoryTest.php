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
use Uphptime\Notification\Channel\GraphMailChannel;
use Uphptime\Notification\Channel\GraphMailChannelFactory;
use Uphptime\Notification\ChannelConfig;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Notification\Http\FakeHttpPoster;
use Uphptime\Tests\Support\FakeClock;

final class GraphMailChannelFactoryTest extends TestCase
{
    private const VALID = [
        'tenant_id' => '11111111-2222-3333-4444-555555555555',
        'client_id' => '66666666-7777-8888-9999-000000000000',
        'client_secret' => 'graph_secret',
        'from' => 'alerts@example.com',
        'to' => ['ops@example.com'],
    ];

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidSettings(): array
    {
        $without = static fn(string $key): array => array_diff_key(self::VALID, [$key => 1]);

        return [
            'no tenant' => [$without('tenant_id')],
            'no client id' => [$without('client_id')],
            'no secret' => [$without('client_secret')],
            'no from' => [$without('from')],
            'no to' => [$without('to')],
            'tenant with a slash' => [['tenant_id' => 'x/../y'] + self::VALID],
            'tenant not a string' => [['tenant_id' => 5] + self::VALID],
            'client id not a guid' => [['client_id' => 'not-a-guid'] + self::VALID],
            'bad secret name' => [['client_secret' => 'Graph Secret'] + self::VALID],
            'bad from' => [['from' => 'nope'] + self::VALID],
            'bad recipient' => [['to' => ['ops@example.com', 'nope']] + self::VALID],
            'recipient not a string' => [['to' => [5]] + self::VALID],
            'empty recipients' => [['to' => []] + self::VALID],
            'too many recipients' => [['to' => array_fill(0, 21, 'a@example.com')] + self::VALID],
            'save flag not a boolean' => [['save_to_sent_items' => 'yes'] + self::VALID],
            'zero timeout' => [['timeout_seconds' => 0] + self::VALID],
            'unknown setting' => [['secrt' => 'typo'] + self::VALID],
        ];
    }

    public function testAcceptsADomainTenantAndASingleRecipientString(): void
    {
        $settings = ['tenant_id' => 'contoso.onmicrosoft.com', 'to' => 'ops@example.com'] + self::VALID;

        self::assertInstanceOf(GraphMailChannel::class, $this->factory()->create(ChannelConfig::fromArray('mail', ['type' => 'graph_mail', ...$settings])));
    }

    public function testBuildsAChannelFromValidSettings(): void
    {
        self::assertInstanceOf(GraphMailChannel::class, $this->factory()->create(ChannelConfig::fromArray('mail', ['type' => 'graph_mail', ...self::VALID])));
    }

    /** @param array<string, mixed> $settings */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSettings')]
    public function testRejectsInvalidSettings(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->factory()->create(ChannelConfig::fromArray('mail', ['type' => 'graph_mail', ...$settings]));
    }

    public function testTypeIsGraphMail(): void
    {
        self::assertSame('graph_mail', $this->factory()->type());
    }

    private function factory(): GraphMailChannelFactory
    {
        $secrets = new SecretStore(sys_get_temp_dir() . '/uphptime-no-secrets.json', new AtomicWriter(), static fn(string $name): false => false);

        return new GraphMailChannelFactory($secrets, new FakeHttpPoster(), new FakeClock('2026-01-01T00:00:00+00:00'));
    }
}
