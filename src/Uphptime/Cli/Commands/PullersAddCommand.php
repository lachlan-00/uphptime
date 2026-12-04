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

use DateTimeImmutable;
use InvalidArgumentException;
use Uphptime\Cli\ArgvOptions;
use Uphptime\Cli\CommandInterface;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Cli\PullerOptions;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Puller\PullerToken;
use Uphptime\Storage\PullerRepositoryInterface;
use Uphptime\Support\ClockInterface;

// Adds a puller with its first key; the token is printed once and only its hash is kept.
final class PullersAddCommand implements CommandInterface
{
    public function __construct(
        private readonly PullerRepositoryInterface $pullerRepository,
        private readonly ClockInterface $clock,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);

        try {
            foreach (['id', 'label'] as $required) {
                if (!isset($options[$required])) {
                    throw new InvalidArgumentException(sprintf('Missing required --%s option.', $required));
                }
            }

            $id = PullerOptions::id($options['id']);
            if ($this->pullerRepository->find($id) instanceof Puller) {
                throw new InvalidArgumentException(sprintf('A puller with id "%s" already exists.', $id));
            }

            $groups     = PullerOptions::csv($options['groups'] ?? '');
            $eventKinds = PullerOptions::eventKinds($options['events'] ?? '');
            $rateLimit  = isset($options['rate-limit']) ? PullerOptions::rateLimit($options['rate-limit']) : null;
            $expiresAt  = isset($options['expires']) ? PullerOptions::expiry($options['expires']) : null;
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->output->writeErrorLine(json_encode(['error' => $invalidArgumentException->getMessage()], JSON_THROW_ON_ERROR));

            return 1;
        }

        $credentials = $this->newCredentials($expiresAt);

        $this->pullerRepository->save(new Puller($id, $options['label'], true, Puller::allowedScopes(), $groups, $eventKinds, $rateLimit, [$credentials['key']]));

        $this->output->writeLine(json_encode([
            'id' => $id,
            'label' => $options['label'],
            'key_id' => $credentials['key']->keyId,
            'token' => $credentials['token'],
            'note' => 'Store the token now; it cannot be shown again.',
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }

    /** @return array{key: PullerKey, token: string} */
    private function newCredentials(?DateTimeImmutable $expiresAt): array
    {
        // A key id is the global lookup handle, so a fresh one must never match an existing key.
        do {
            $generated = PullerToken::generate();
        } while ($this->pullerRepository->findByKeyId($generated['keyId']) !== null);

        return ['key' => new PullerKey($generated['keyId'], $generated['hash'], true, $this->clock->now(), $expiresAt), 'token' => $generated['token']];
    }
}
