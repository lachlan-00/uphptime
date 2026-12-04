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

namespace Uphptime\Cli\Commands;

use Uphptime\Cli\ArgvOptions;
use Uphptime\Cli\CommandInterface;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Storage\PullerRepositoryInterface;

// Removes one key outright (manual revocation), leaving the puller and its other keys alone.
final class PullersKeysRetireCommand implements CommandInterface
{
    public function __construct(
        private readonly PullerRepositoryInterface $pullerRepository,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);
        $id      = $options['id'] ?? null;
        $keyId   = $options['key-id'] ?? null;

        if ($id === null || $keyId === null) {
            return $this->fail('Missing required --id or --key-id option.');
        }

        $puller = $this->pullerRepository->find($id);
        if (!$puller instanceof Puller) {
            return $this->fail(sprintf('No puller with id "%s".', $id));
        }

        if (!$puller->findKey($keyId) instanceof PullerKey) {
            return $this->fail(sprintf('Puller "%s" has no key "%s".', $id, $keyId));
        }

        $remaining = array_values(array_filter($puller->keys, static fn(PullerKey $key): bool => $key->keyId !== $keyId));
        $this->pullerRepository->save($puller->withKeys($remaining));

        $this->output->writeLine(json_encode(['id' => $id, 'retired_key_id' => $keyId, 'remaining_keys' => count($remaining)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }

    private function fail(string $message): int
    {
        $this->output->writeErrorLine(json_encode(['error' => $message], JSON_THROW_ON_ERROR));

        return 1;
    }
}
