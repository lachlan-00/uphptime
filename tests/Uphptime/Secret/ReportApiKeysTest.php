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

namespace Uphptime\Tests\Secret;

use PHPUnit\Framework\TestCase;
use Uphptime\Config\Config;
use Uphptime\Secret\ReportApiKeys;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Support\FakeClock;

final class ReportApiKeysTest extends TestCase
{
    private FakeClock $clock;
    private string $directory;

    public function testALegacyPlaintextKeyInConfigStillWorks(): void
    {
        $keys = $this->keys('legacy-key');

        self::assertTrue($keys->isConfigured());
        self::assertTrue($keys->verify('legacy-key'));
        self::assertFalse($keys->verify('wrong'));
    }

    public function testAZeroOverlapCutsTheOldKeyOffAtOnce(): void
    {
        $keys  = $this->keys();
        $first = $keys->rotate(0)['key'];

        $second = $keys->rotate(0)['key'];

        self::assertFalse($keys->verify($first));
        self::assertTrue($keys->verify($second));
    }

    public function testNothingIsConfiguredByDefault(): void
    {
        $keys = $this->keys();

        self::assertFalse($keys->isConfigured());
        self::assertFalse($keys->verify('anything'));
    }

    public function testOnceAHashedKeyIsSetThePlaintextConfigKeyIsIgnored(): void
    {
        $keys = $this->keys('legacy-key');

        $rotated = $keys->rotate(0);

        self::assertTrue($rotated['legacyConfigKeyIgnored']);
        self::assertTrue($keys->verify($rotated['key']));
        self::assertFalse($keys->verify('legacy-key'));
    }

    public function testRotateReturnsAKeyThatVerifiesAndStoresOnlyItsHash(): void
    {
        $keys = $this->keys();

        $rotated = $keys->rotate(24);

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $rotated['key']);
        self::assertTrue($keys->isConfigured());
        self::assertTrue($keys->verify($rotated['key']));
        self::assertFalse($keys->verify('wrong'));
        self::assertStringNotContainsString($rotated['key'], (string) file_get_contents($this->directory . '/secrets.json'));
        self::assertNull($rotated['previousExpiresAt']);
        self::assertFalse($rotated['legacyConfigKeyIgnored']);
    }

    public function testRotatingTwiceKeepsOnlyTheLatestPreviousKey(): void
    {
        $keys  = $this->keys();
        $first = $keys->rotate(0)['key'];
        $keys->rotate(24);

        $third = $keys->rotate(24)['key'];

        self::assertFalse($keys->verify($first));
        self::assertTrue($keys->verify($third));
    }

    public function testTheLegacyKeyKeepsWorkingDuringTheOverlap(): void
    {
        $keys = $this->keys('legacy-key');

        $rotated = $keys->rotate(24);

        self::assertSame('2026-01-02T00:00:00+00:00', $rotated['previousExpiresAt']?->format(DATE_ATOM));
        self::assertTrue($keys->verify('legacy-key'));

        $this->clock->advance('+23 hours');
        self::assertTrue($keys->verify('legacy-key'));

        $this->clock->advance('+1 hour');
        self::assertFalse($keys->verify('legacy-key'));
        self::assertTrue($keys->verify($rotated['key']));
    }

    public function testTheOldHashedKeyKeepsWorkingDuringTheOverlap(): void
    {
        $keys  = $this->keys();
        $first = $keys->rotate(0)['key'];

        $second = $keys->rotate(24)['key'];

        self::assertTrue($keys->verify($first));
        self::assertTrue($keys->verify($second));

        $this->clock->advance('+25 hours');
        self::assertFalse($keys->verify($first));
        self::assertTrue($keys->verify($second));
    }

    protected function setUp(): void
    {
        $this->clock     = new FakeClock('2026-01-01T00:00:00+00:00');
        $this->directory = sys_get_temp_dir() . '/uphptime-report-keys-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function keys(string $legacyKey = ''): ReportApiKeys
    {
        $store = new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);

        return new ReportApiKeys($store, new Config('data', 300, 90, 10, 240, 900, 'uphptime-test', 'UTC', reportApiKey: $legacyKey), $this->clock);
    }
}
