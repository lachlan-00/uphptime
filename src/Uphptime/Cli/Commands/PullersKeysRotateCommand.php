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

// Adds a new key and lets the usable old ones expire after an overlap (24 hours by default, 0 to cut them off now), so a script can switch over without a gap.
final class PullersKeysRotateCommand implements CommandInterface
{
    private const DEFAULT_OVERLAP_HOURS = 24;

    public function __construct(
        private readonly PullerRepositoryInterface $pullerRepository,
        private readonly ClockInterface $clock,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);

        try {
            if (!isset($options['id'])) {
                throw new InvalidArgumentException('Missing required --id option.');
            }

            $puller = $this->pullerRepository->find($options['id']);
            if (!$puller instanceof Puller) {
                throw new InvalidArgumentException(sprintf('No puller with id "%s".', $options['id']));
            }

            $overlapHours = $this->overlapHours($options['overlap-hours'] ?? (string) self::DEFAULT_OVERLAP_HOURS);
            $expiresAt    = isset($options['expires']) ? PullerOptions::expiry($options['expires']) : null;
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->output->writeErrorLine(json_encode(['error' => $invalidArgumentException->getMessage()], JSON_THROW_ON_ERROR));

            return 1;
        }

        $now         = $this->clock->now();
        $cutoff      = $now->modify(sprintf('+%d hours', $overlapHours));
        $generated   = $this->newToken();
        $keys        = array_map(fn(PullerKey $key): PullerKey => $this->limited($key, $now, $cutoff), $puller->keys);
        $replacement = new PullerKey($generated['keyId'], $generated['hash'], true, $now, $expiresAt);

        $this->pullerRepository->save($puller->withKeys([...$keys, $replacement]));

        $this->output->writeLine(json_encode([
            'id' => $puller->id,
            'new_key_id' => $replacement->keyId,
            'token' => $generated['token'],
            'old_keys_expire_at' => $cutoff->format(DATE_ATOM),
            'note' => 'Store the token now; it cannot be shown again.',
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }

    // A key already unusable or expiring sooner keeps its own expiry; otherwise it expires at the cutoff.
    private function limited(PullerKey $key, DateTimeImmutable $now, DateTimeImmutable $cutoff): PullerKey
    {
        if (!$key->isUsableAt($now) || ($key->expiresAt instanceof DateTimeImmutable && $key->expiresAt <= $cutoff)) {
            return $key;
        }

        return $key->withExpiresAt($cutoff);
    }

    // A key id is the global lookup handle, so a fresh one must never match an existing key.
    /** @return array{keyId: string, secret: string, token: string, hash: string} */
    private function newToken(): array
    {
        do {
            $generated = PullerToken::generate();
        } while ($this->pullerRepository->findByKeyId($generated['keyId']) !== null);

        return $generated;
    }

    private function overlapHours(string $value): int
    {
        if (preg_match('/^\d{1,4}$/D', $value) !== 1) {
            throw new InvalidArgumentException('The --overlap-hours option must be a whole number of hours.');
        }

        return (int) $value;
    }
}
