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

namespace Uphptime\Puller;

// A bearer token "uph_<key id>.<secret>": the key id locates the key, and only a hash of the high-entropy secret is stored.
final class PullerToken
{
    private const PATTERN = '/^uph_([a-f0-9]{12})\.([A-Za-z0-9_-]{43})$/D';

    /** @return array{keyId: string, secret: string, token: string, hash: string} */
    public static function generate(): array
    {
        $keyId  = bin2hex(random_bytes(6));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return ['keyId' => $keyId, 'secret' => $secret, 'token' => sprintf('uph_%s.%s', $keyId, $secret), 'hash' => self::hash($secret)];
    }

    // The secret is 256 random bits, so a plain SHA-256 is enough; there is nothing to brute-force.
    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return array{keyId: string, secret: string}|null */
    public static function parse(string $token): ?array
    {
        if (preg_match(self::PATTERN, $token, $matches) !== 1) {
            return null;
        }

        return ['keyId' => $matches[1], 'secret' => $matches[2]];
    }
}
