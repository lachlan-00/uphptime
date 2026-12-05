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

namespace Uphptime\Tests\Notification\Http;

use Uphptime\Tests\Support\SpawnedPhpServer;

/**
 * A real local HTTP receiver for webhook tests. It logs every request it gets and answers /status/NNN with that
 * status (optionally with ?retry_after= and ?location=), /slow after two seconds, and /big with a 200 000 byte body.
 */
final class WebhookReceiverServer
{
    private readonly string $directory;
    private readonly SpawnedPhpServer $server;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/uphptime-receiver-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0775, true);

        file_put_contents($this->directory . '/router.php', <<<'PHP_WRAP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            file_put_contents(__DIR__ . '/requests.log', json_encode([
                'method' => $_SERVER['REQUEST_METHOD'],
                'path' => $path,
                'headers' => getallheaders(),
                'body' => file_get_contents('php://input'),
            ]) . "\n", FILE_APPEND);

            if ($path === '/slow') {
                sleep(2);
            }

            if ($path === '/big') {
                echo str_repeat('x', 200000);
            }

            if (preg_match('#^/status/(\d{3})$#', $path, $matches) === 1) {
                http_response_code((int) $matches[1]);
                if (isset($_GET['retry_after'])) {
                    header('Retry-After: ' . $_GET['retry_after']);
                }
                if (isset($_GET['location'])) {
                    header('Location: ' . $_GET['location']);
                }
                echo 'a short body';
            }
            PHP_WRAP);

        $this->server = new SpawnedPhpServer($this->directory, $this->directory . '/router.php');
    }

    public function baseUrl(): string
    {
        return $this->server->baseUrl();
    }

    public function clearRequests(): void
    {
        @unlink($this->directory . '/requests.log');
    }

    public function port(): int
    {
        return $this->server->port;
    }

    /** @return list<array{method: string, path: string, headers: array<string, string>, body: string}> */
    public function requests(): array
    {
        $log = $this->directory . '/requests.log';
        if (!is_file($log)) {
            return [];
        }

        return array_map(
            static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", (string) file_get_contents($log)))),
        );
    }

    public function stop(): void
    {
        $this->server->stop();

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        @rmdir($this->directory);
    }
}
