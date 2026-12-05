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

namespace Uphptime\Tests\Storage;

use PHPUnit\Framework\TestCase;
use Uphptime\Storage\DeliveryRepositoryInterface;
use Uphptime\Storage\JsonDeliveryRepository;
use Uphptime\Support\AtomicWriter;

final class JsonDeliveryRepositoryTest extends TestCase
{
    use DeliveryRepositoryContractTests;

    private string $path;

    protected function repository(): DeliveryRepositoryInterface
    {
        return new JsonDeliveryRepository(new AtomicWriter(), $this->path);
    }

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/uphptime-deliveries-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        foreach ([$this->path, $this->path . '.lock'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
