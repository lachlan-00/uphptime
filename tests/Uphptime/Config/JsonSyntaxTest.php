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

namespace Uphptime\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Uphptime\Config\JsonSyntax;

final class JsonSyntaxTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function mistakes(): array
    {
        return [
            'object brackets as a list' => ["{\n  \"a\": [\n    \"b\": {}\n  ]\n}", "line 3, column 8: expected ',' or ']' but found ':' (a list [ ] cannot hold \"name\": value pairs; use { } for an object)"],
            'missing comma between members' => ["{\"a\": 1\n \"b\": 2}", "line 2, column 2: expected ',' or '}' but found '\"'"],
            'trailing comma in an object' => ['{"a": 1,}', "line 1, column 9: expected a \"name\" in quotes but found '}'"],
            'trailing comma in a list' => ['[1, 2,]', "line 1, column 7: expected a value but found ']' (is there a comma after the last item? JSON does not allow one)"],
            'single quotes' => ["{'a': 1}", "line 1, column 2: expected a \"name\" in quotes but found '''"],
            'unquoted name' => ['{a: 1}', "line 1, column 2: expected a \"name\" in quotes but found 'a'"],
            'unquoted text value' => ['{"a": hello}', "line 1, column 7: expected a value but found 'h' (text must be in \"double quotes\")"],
            'missing colon' => ['{"a" 1}', "line 1, column 6: expected ':' after the name but found '1'"],
            'unclosed string' => ['{"a": "oops}', 'line 1, column 7: this string is never closed'],
            'unclosed string at a line end' => ["{\"a\": \"oops}\n", 'line 1, column 13: a line break or control character inside a string (write \n instead)'],
            'unclosed object' => ['{"a": 1', "line 1, column 8: expected ',' or '}' but found the end of the file"],
            'raw newline in a string' => ["{\"a\": \"x\ny\"}", 'line 1, column 9: a line break or control character inside a string (write \n instead)'],
            'bad escape' => ['{"a": "C:\path"}', 'line 1, column 10: an invalid escape (a backslash must be written \\\\)'],
            'short unicode escape' => ['{"a": "\u12"}', 'line 1, column 8: a \u escape needs four hex digits'],
            'leading zero' => ['{"a": 01}', "line 1, column 8: expected ',' or '}' but found '1'"],
            'text after the document' => ['{} {}', "line 1, column 4: unexpected '{' after the end of the JSON"],
            'empty file' => ['', 'line 1, column 1: expected a value but found the end of the file'],
            'a comment' => ["{\n// note\n\"a\": 1}", "line 2, column 1: expected a \"name\" in quotes but found '/'"],
        ];
    }

    /** @return array<string, array{string}> */
    public static function valid(): array
    {
        return [
            'empty object' => ['{}'],
            'empty list' => ['[]'],
            'nested' => ['{"a": [1, 2.5, -3e+2, true, false, null, {"b": "c\"\\\/\b\f\n\r\t\u00e9"}]}'],
            'whitespace around' => ["  \n\t{ \"a\" : 1 }\r\n "],
            'scalar' => ['"text"'],
            'multibyte text' => ['{"a": "café ☕"}'],
        ];
    }

    #[DataProvider('valid')]
    public function testAcceptsValidJson(string $json): void
    {
        self::assertNull(JsonSyntax::explain($json));
    }

    // Guards the hand-written parser against json_decode: for thousands of mangled copies of a real-looking config,
    // both must agree on whether the text is valid, and an invalid one must always get a position.
    public function testAgreesWithJsonDecodeOnMutatedDocuments(): void
    {
        $base = (string) json_encode([
            'data_dir' => 'data', 'retention_days' => 90, 'ratio' => 0.07, 'flag' => true, 'nothing' => null,
            'ports' => [21, 22, 443], 'notify_channels' => ['ops' => ['type' => 'webhook', 'events' => ['down', 'recovered']]],
            'text' => "quo\"te\\ and /slash and é",
        ], JSON_PRETTY_PRINT);
        $alphabet = ['{', '}', '[', ']', ',', ':', '"', "'", '\\', '-', '0', '1', 'e', '.', ' ', "\n", 'n', 't', 'x', '/'];

        mt_srand(20260101);

        for ($round = 0; $round < 4000; ++$round) {
            $text = $base;
            for ($edit = mt_rand(1, 3); $edit > 0; --$edit) {
                $position = mt_rand(0, strlen($text));
                $text     = match (mt_rand(0, 2)) {
                    0 => substr($text, 0, $position) . substr($text, $position + 1),
                    1 => substr($text, 0, $position) . $alphabet[mt_rand(0, count($alphabet) - 1)] . substr($text, $position),
                    default => substr($text, 0, $position) . $alphabet[mt_rand(0, count($alphabet) - 1)] . substr($text, $position + 1),
                };
            }

            json_decode($text);
            $phpSaysValid = json_last_error() === JSON_ERROR_NONE;
            $explained    = JsonSyntax::explain($text);

            self::assertSame($phpSaysValid, $explained === null, sprintf("Disagreement (PHP says %s, parser said %s) on:\n%s", $phpSaysValid ? 'valid' : 'invalid', var_export($explained, true), $text));
            if ($explained !== null) {
                self::assertMatchesRegularExpression('/^line \d+, column \d+: /', $explained);
            }
        }
    }

    #[DataProvider('mistakes')]
    public function testSaysWhereTheFirstMistakeIs(string $json, string $expected): void
    {
        self::assertSame($expected, JsonSyntax::explain($json));
    }
}
