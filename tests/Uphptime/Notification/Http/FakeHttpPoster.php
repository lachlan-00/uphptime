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

use Throwable;
use Uphptime\Notification\Http\HttpPosterInterface;
use Uphptime\Notification\Http\HttpPostResult;

// Records each POST and answers with queued results (a Throwable in the queue is thrown); an empty queue answers 200.
final class FakeHttpPoster implements HttpPosterInterface
{
    /** @var list<array{url: string, headers: string[], body: string, timeout: float}> */
    public array $requests = [];

    /** @var list<HttpPostResult|Throwable> */
    private array $queue = [];

    public function answer(HttpPostResult|Throwable $result): void
    {
        $this->queue[] = $result;
    }

    public function header(int $request, string $name): ?string
    {
        foreach ($this->requests[$request]['headers'] as $line) {
            if (str_starts_with(strtolower($line), strtolower($name) . ': ')) {
                return substr($line, strlen($name) + 2);
            }
        }

        return null;
    }

    public function post(string $url, array $headers, string $body, float $timeoutSeconds): HttpPostResult
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];

        $next = array_shift($this->queue) ?? new HttpPostResult(200);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}
