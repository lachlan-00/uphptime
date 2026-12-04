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

namespace Uphptime\Tests\Puller;

use PHPUnit\Framework\TestCase;
use Uphptime\Puller\PullerToken;

final class PullerTokenTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function malformedTokens(): array
    {
        $secret = str_repeat('a', 43);

        return [
            'empty' => [''],
            'no prefix' => ['abcdef012345.' . $secret],
            'short key id' => ['uph_abcdef0123.' . $secret],
            'upper-case key id' => ['uph_ABCDEF012345.' . $secret],
            'short secret' => ['uph_abcdef012345.' . substr($secret, 1)],
            'missing dot' => ['uph_abcdef012345' . $secret],
            'trailing text' => ['uph_abcdef012345.' . $secret . 'x'],
            'trailing newline' => ["uph_abcdef012345.{$secret}\n"],
        ];
    }

    public function testAGeneratedTokenParsesBackToItsKeyIdAndSecret(): void
    {
        $generated = PullerToken::generate();

        $parsed = PullerToken::parse($generated['token']);

        self::assertSame(['keyId' => $generated['keyId'], 'secret' => $generated['secret']], $parsed);
        self::assertSame(PullerToken::hash($generated['secret']), $generated['hash']);
    }

    /** @dataProvider malformedTokens */
    public function testMalformedTokensDoNotParse(string $token): void
    {
        self::assertNull(PullerToken::parse($token));
    }

    public function testTheStoredHashIsNotTheSecret(): void
    {
        $generated = PullerToken::generate();

        self::assertNotSame($generated['secret'], $generated['hash']);
        self::assertStringNotContainsString($generated['secret'], $generated['hash']);
    }

    public function testTokensAreUnique(): void
    {
        self::assertNotSame(PullerToken::generate()['token'], PullerToken::generate()['token']);
    }
}
