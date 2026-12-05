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

namespace Uphptime\Tests\Cli;

use PHPUnit\Framework\TestCase;

// The real bin/uphptime against a broken config file: a clear one-line message and exit 1, never a PHP stack trace.
final class BrokenConfigTest extends TestCase
{
    private string $directory;

    public function testConfigCheckStillRunsAndPointsAtTheMistake(): void
    {
        [$exit, $stdout, $stderr] = $this->runCommand('config:check');

        self::assertSame(1, $exit);
        self::assertStringContainsString('line 3, column 10', $stderr);
        self::assertStringNotContainsString('Stack trace', $stdout . $stderr);
    }

    public function testOtherCommandsFailWithOneClearLine(): void
    {
        [$exit, $stdout, $stderr] = $this->runCommand('notify:list');

        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Config file is not valid JSON, line 3, column 10', $stderr);
        self::assertStringContainsString('config:check', $stderr);
        self::assertStringNotContainsString('Stack trace', $stderr);
        self::assertStringNotContainsString('Fatal error', $stderr);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-broken-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory . '/node.json', "{\n  \"notify_channels\": [\n    \"ops\": {}\n  ]\n}\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    /** @return array{int, string, string} */
    private function runCommand(string $command): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', dirname(__DIR__, 3) . '/bin/uphptime', $command],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->directory,
            array_merge(getenv(), ['UPHPTIME_CONFIG_PATH' => $this->directory . '/node.json']),
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
