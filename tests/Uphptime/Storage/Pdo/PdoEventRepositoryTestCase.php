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

namespace Uphptime\Tests\Storage\Pdo;

use PHPUnit\Framework\TestCase;
use Uphptime\Storage\EventRepositoryInterface;
use Uphptime\Storage\Pdo\PdoEventRepository;
use Uphptime\Tests\Storage\EventRepositoryContractTests;

// Dialect-agnostic coverage for PdoEventRepository, run against both real engines.
abstract class PdoEventRepositoryTestCase extends TestCase
{
    use EventRepositoryContractTests;
    use PdoRepositoryTestHelpers;

    private \PDO $pdo;

    abstract protected function dialectName(): string;

    protected function repository(): EventRepositoryInterface
    {
        return new PdoEventRepository($this->pdo, $this->dialectFor($this->dialectName()));
    }

    protected function setUp(): void
    {
        $this->pdo = $this->connectOrSkip($this->dialectName());
    }
}
