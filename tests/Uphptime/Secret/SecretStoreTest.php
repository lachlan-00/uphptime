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
use Uphptime\Secret\SecretFileException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;

final class SecretStoreTest extends TestCase
{
    private string $directory;
    private string $path;

    /** @return array<string, array<int, string>> */
    public static function invalidFiles(): array
    {
        return [
            'not json' => ['nope'],
            'a list' => ['["a"]'],
            'a non-string value' => ['{"a": 5}'],
            'empty file' => [''],
        ];
    }

    /** @return array<string, array<int, string>> */
    public static function invalidNames(): array
    {
        return [
            'upper case' => ['Webhook'],
            'dash' => ['web-hook'],
            'leading digit' => ['1hook'],
            'empty' => [''],
            'too long' => [str_repeat('a', 65)],
        ];
    }

    public function testAllowsAGroupReadableFile(): void
    {
        $this->skipOnWindows();
        $this->writeFile('{"a": "b"}', 0640);

        self::assertSame('b', $this->store()->get('a'));
    }

    public function testAMissingFileHoldsNothing(): void
    {
        self::assertNull($this->store()->get('webhook_teams'));
    }

    public function testAnEmptyEnvironmentValueCountsAsUnset(): void
    {
        self::assertNull($this->store(['UPHPTIME_SECRET_WEBHOOK_TEAMS' => ''])->get('webhook_teams'));
    }

    public function testEnvironmentWorksWithNoFileAtAll(): void
    {
        self::assertSame('from-env', $this->store(['UPHPTIME_SECRET_X' => 'from-env'])->get('x'));
    }

    public function testFallsBackToTheEnvironmentWhenTheFileHasNoEntry(): void
    {
        $this->writeFile('{}', 0600);

        $store = $this->store(['UPHPTIME_SECRET_WEBHOOK_TEAMS' => 'from-env']);

        self::assertSame('from-env', $store->get('webhook_teams'));
    }

    public function testReadsASecretFromTheFile(): void
    {
        $this->writeFile('{"webhook_teams": "from-file"}', 0600);

        self::assertSame('from-file', $this->store()->get('webhook_teams'));
    }

    public function testRefusesAFileOthersCanRead(): void
    {
        $this->skipOnWindows();
        $this->writeFile('{"a": "b"}', 0644);

        $this->expectException(SecretFileException::class);
        $this->expectExceptionMessage('chmod 600');

        $this->store()->get('a');
    }

    public function testRefusesAFileThatGroupCanWrite(): void
    {
        $this->skipOnWindows();
        $this->writeFile('{"a": "b"}', 0660);

        $this->expectException(SecretFileException::class);

        $this->store()->get('a');
    }

    /** @dataProvider invalidFiles */
    public function testRejectsAnInvalidFile(string $contents): void
    {
        $this->writeFile($contents, 0600);

        $this->expectException(SecretFileException::class);

        $this->store()->get('a');
    }

    /** @dataProvider invalidNames */
    public function testRejectsAnInvalidName(string $name): void
    {
        $this->expectException(SecretFileException::class);

        $this->store()->get($name);
    }

    public function testTheFileWinsOverTheEnvironment(): void
    {
        $this->writeFile('{"webhook_teams": "from-file"}', 0600);

        $store = $this->store(['UPHPTIME_SECRET_WEBHOOK_TEAMS' => 'from-env']);

        self::assertSame('from-file', $store->get('webhook_teams'));
    }

    public function testUpdateCreatesTheFileOwnerOnly(): void
    {
        $this->skipOnWindows();

        $this->store()->update(['webhook_teams' => 'secret']);

        self::assertSame(0600, fileperms($this->path) & 0777);
        self::assertSame('secret', $this->store()->get('webhook_teams'));
    }

    public function testUpdateKeepsAnOperatorChosenMode(): void
    {
        $this->skipOnWindows();
        $this->writeFile('{"a": "b"}', 0640);

        $this->store()->update(['c' => 'd']);

        self::assertSame(0640, fileperms($this->path) & 0777);
    }

    public function testUpdateKeepsOtherSecretsAndRemovesNullOnes(): void
    {
        $this->writeFile('{"keep": "1", "drop": "2"}', 0600);

        $this->store()->update(['added' => '3', 'drop' => null]);

        $fresh = $this->store();
        self::assertSame('1', $fresh->get('keep'));
        self::assertSame('3', $fresh->get('added'));
        self::assertNull($fresh->get('drop'));
    }

    public function testUpdateRefusesToOverwriteAnInvalidFile(): void
    {
        $this->writeFile('not json', 0600);

        try {
            $this->store()->update(['c' => 'd']);
            self::fail('Expected SecretFileException.');
        } catch (SecretFileException) {
            self::assertSame('not json', file_get_contents($this->path));
        }
    }

    public function testUpdateRefusesToRewriteAnUnsafeFile(): void
    {
        $this->skipOnWindows();
        $this->writeFile('{"a": "b"}', 0666);

        $this->expectException(SecretFileException::class);

        try {
            $this->store()->update(['c' => 'd']);
        } finally {
            self::assertSame('{"a": "b"}', file_get_contents($this->path));
        }
    }

    public function testUpdateSeesItsOwnWriteWithoutANewInstance(): void
    {
        $store = $this->store();
        self::assertNull($store->get('a'));

        $store->update(['a' => 'b']);

        self::assertSame('b', $store->get('a'));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-secrets-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->path = $this->directory . '/secrets.json';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function skipOnWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('POSIX file modes only.');
        }
    }

    /** @param array<string, string> $environment */
    private function store(array $environment = []): SecretStore
    {
        return new SecretStore($this->path, new AtomicWriter(), static fn(string $name): string|false => $environment[$name] ?? false);
    }

    private function writeFile(string $contents, int $mode): void
    {
        file_put_contents($this->path, $contents);
        chmod($this->path, $mode);
    }
}
