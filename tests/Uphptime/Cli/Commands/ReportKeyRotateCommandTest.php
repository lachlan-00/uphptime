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

namespace Uphptime\Tests\Cli\Commands;

use PHPUnit\Framework\TestCase;
use Uphptime\Cli\Commands\ReportKeyRotateCommand;
use Uphptime\Config\Config;
use Uphptime\Secret\ReportApiKeys;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Support\FakeClock;

final class ReportKeyRotateCommandTest extends TestCase
{
    private string $directory;

    /** @return array<string, array<int, string>> */
    public static function invalidOverlaps(): array
    {
        return [
            'text' => ['soon'],
            'negative' => ['-1'],
            'too large' => ['100000'],
            'empty' => [''],
        ];
    }

    public function testAnUnsafeSecretsFileIsReportedNotThrown(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('POSIX file modes only.');
        }

        file_put_contents($this->directory . '/secrets.json', '{}');
        chmod($this->directory . '/secrets.json', 0666);
        $output = new FakeConsoleOutput();

        $exitCode = (new ReportKeyRotateCommand($this->keys(), $output))->run([]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('chmod 600', (string) $output->lastErrorLine());
    }

    public function testAZeroOverlapCutsTheOldKeyOff(): void
    {
        $keys = $this->keys('legacy-key');

        (new ReportKeyRotateCommand($keys, new FakeConsoleOutput()))->run(['--overlap-hours=0']);

        self::assertFalse($keys->verify('legacy-key'));
    }

    public function testPrintsTheNewKeyOnceAndItVerifies(): void
    {
        $output = new FakeConsoleOutput();
        $keys   = $this->keys();

        $exitCode = (new ReportKeyRotateCommand($keys, $output))->run([]);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        self::assertTrue($keys->verify($printed['key']));
        self::assertNull($printed['previous_key_expires_at']);
        self::assertArrayNotHasKey('warning', $printed);
    }

    /** @dataProvider invalidOverlaps */
    public function testRejectsAnInvalidOverlapAndChangesNothing(string $overlap): void
    {
        $output = new FakeConsoleOutput();
        $keys   = $this->keys('legacy-key');

        $exitCode = (new ReportKeyRotateCommand($keys, $output))->run(['--overlap-hours=' . $overlap]);

        self::assertSame(1, $exitCode);
        self::assertNotNull($output->lastErrorLine());
        self::assertTrue($keys->verify('legacy-key'));
        self::assertFileDoesNotExist($this->directory . '/secrets.json');
    }

    public function testTheOldKeyExpiresAfterTheDefaultOverlap(): void
    {
        $output = new FakeConsoleOutput();
        $keys   = $this->keys('legacy-key');

        (new ReportKeyRotateCommand($keys, $output))->run([]);

        $printed = $output->lastLineDecoded();
        self::assertSame('2026-01-02T00:00:00+00:00', $printed['previous_key_expires_at']);
        self::assertStringContainsString('node.json', $printed['warning']);
        self::assertTrue($keys->verify('legacy-key'));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-report-key-cli-' . bin2hex(random_bytes(4));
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

        return new ReportApiKeys($store, new Config('data', 300, 90, 10, 240, 900, 'uphptime-test', 'UTC', reportApiKey: $legacyKey), new FakeClock('2026-01-01T00:00:00+00:00'));
    }
}
