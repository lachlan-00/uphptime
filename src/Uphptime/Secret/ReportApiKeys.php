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

namespace Uphptime\Secret;

use DateInterval;
use DateTimeImmutable;
use Exception;
use Uphptime\Config\Config;
use Uphptime\Support\ClockInterface;

/**
 * The report API's shared bearer key. Only a SHA-256 hash of it is stored (in the secrets file), so the key itself
 * cannot be recovered from the node; the key is 256 random bits, so a plain hash is enough. A hashed key, once set,
 * replaces any plaintext report_api_key left in node.json, which keeps working until the first rotation.
 */
final class ReportApiKeys
{
    public const CURRENT_HASH = 'report_api_key_hash';

    public const PREVIOUS_EXPIRES_AT = 'report_api_key_previous_expires_at';

    public const PREVIOUS_HASH = 'report_api_key_previous_hash';

    public function __construct(
        private readonly SecretStore $secrets,
        private readonly Config $config,
        private readonly ClockInterface $clock,
    ) {}

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    // Whether any key is set; if not, the report API stays switched off.
    public function isConfigured(): bool
    {
        return $this->secrets->get(self::CURRENT_HASH) !== null || $this->config->reportApiKey !== '';
    }

    // Replaces the key with a new one and returns it, the only time it exists in plain text. The old key (or the
    // plaintext one from node.json) keeps working for $overlapHours, so a script can switch over without a gap.
    /** @return array{key: string, previousExpiresAt: ?DateTimeImmutable, legacyConfigKeyIgnored: bool} */
    public function rotate(int $overlapHours): array
    {
        $now          = $this->clock->now();
        $key          = bin2hex(random_bytes(32));
        $previousHash = $this->secrets->get(self::CURRENT_HASH)
            ?? ($this->config->reportApiKey === '' ? null : self::hash($this->config->reportApiKey));

        $expiresAt = $previousHash !== null && $overlapHours > 0 ? $now->add(new DateInterval(sprintf('PT%dH', $overlapHours))) : null;

        $this->secrets->update([
            self::CURRENT_HASH => self::hash($key),
            self::PREVIOUS_HASH => $expiresAt instanceof DateTimeImmutable ? $previousHash : null,
            self::PREVIOUS_EXPIRES_AT => $expiresAt?->format(DATE_ATOM),
        ]);

        return ['key' => $key, 'previousExpiresAt' => $expiresAt, 'legacyConfigKeyIgnored' => $this->config->reportApiKey !== ''];
    }

    public function verify(string $provided): bool
    {
        $currentHash = $this->secrets->get(self::CURRENT_HASH);
        if ($currentHash === null) {
            return $this->config->reportApiKey !== '' && hash_equals($this->config->reportApiKey, $provided);
        }

        $providedHash    = self::hash($provided);
        $matchesCurrent  = hash_equals($currentHash, $providedHash);
        $previousHash    = $this->usablePreviousHash();
        $matchesPrevious = $previousHash !== null && hash_equals($previousHash, $providedHash);

        return $matchesCurrent || $matchesPrevious;
    }

    private function usablePreviousHash(): ?string
    {
        $hash    = $this->secrets->get(self::PREVIOUS_HASH);
        $expires = $this->secrets->get(self::PREVIOUS_EXPIRES_AT);
        if ($hash === null || $expires === null) {
            return null;
        }

        try {
            $expiresAt = new DateTimeImmutable($expires);
        } catch (Exception) {
            return null;
        }

        return $expiresAt > $this->clock->now() ? $hash : null;
    }
}
