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

namespace Uphptime\Config;

/**
 * Finds the first syntax error in a JSON document and says where it is, because json_decode only ever reports
 * "Syntax error". Returns null for text it considers valid, so a caller keeps json_last_error_msg() for the cases it
 * does not cover (invalid UTF-8, nesting too deep).
 */
final class JsonSyntax
{
    private const MAX_DEPTH = 512;

    private const WHITESPACE = " \t\n\r";

    private int $offset = 0;

    private function __construct(private readonly string $text) {}

    // For example "line 66, column 24: expected ',' or ']' but found ':'"; null when the text parses.
    public static function explain(string $text): ?string
    {
        $parser = new self($text);

        try {
            $parser->skipWhitespace();
            $parser->value(0);
            $parser->skipWhitespace();
            if ($parser->offset < strlen($text)) {
                throw new JsonSyntaxFailure($parser->offset, 'unexpected ' . $parser->describe($parser->offset) . ' after the end of the JSON');
            }
        } catch (JsonSyntaxFailure $failure) {
            return self::position($text, $failure->offset) . ': ' . $failure->getMessage();
        }

        return null;
    }

    private static function position(string $text, int $offset): string
    {
        $before = substr($text, 0, $offset);
        $line   = substr_count($before, "\n") + 1;
        $column = $offset - ((int) strrpos("\n" . $before, "\n")) + 1;

        return sprintf('line %d, column %d', $line, $column);
    }

    private function describe(int $offset): string
    {
        $char = $this->text[$offset] ?? '';

        return $char === '' ? 'the end of the file' : "'" . $char . "'";
    }

    private function expect(string $char, string $message): void
    {
        if (($this->text[$this->offset] ?? '') !== $char) {
            throw new JsonSyntaxFailure($this->offset, $message . ' but found ' . $this->describe($this->offset));
        }

        ++$this->offset;
    }

    private function list(int $depth): void
    {
        ++$this->offset;
        $this->skipWhitespace();
        if (($this->text[$this->offset] ?? '') === ']') {
            ++$this->offset;

            return;
        }

        while (true) {
            $this->value($depth + 1);
            $this->skipWhitespace();

            $char = $this->text[$this->offset] ?? '';
            if ($char === ']') {
                ++$this->offset;

                return;
            }

            if ($char !== ',') {
                $hint = $char === ':' ? ' (a list [ ] cannot hold "name": value pairs; use { } for an object)' : '';

                throw new JsonSyntaxFailure($this->offset, 'expected \',\' or \']\' but found ' . $this->describe($this->offset) . $hint);
            }

            ++$this->offset;
            $this->skipWhitespace();
        }
    }

    private function number(): void
    {
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $this->text, $matches, 0, $this->offset) !== 1) {
            throw new JsonSyntaxFailure($this->offset, 'not a valid number');
        }

        $this->offset += strlen($matches[0]);
    }

    private function object(int $depth): void
    {
        ++$this->offset;
        $this->skipWhitespace();
        if (($this->text[$this->offset] ?? '') === '}') {
            ++$this->offset;

            return;
        }

        while (true) {
            if (($this->text[$this->offset] ?? '') !== '"') {
                throw new JsonSyntaxFailure($this->offset, 'expected a "name" in quotes but found ' . $this->describe($this->offset));
            }

            $this->string();
            $this->skipWhitespace();
            $this->expect(':', 'expected \':\' after the name');
            $this->skipWhitespace();
            $this->value($depth + 1);
            $this->skipWhitespace();

            $char = $this->text[$this->offset] ?? '';
            if ($char === '}') {
                ++$this->offset;

                return;
            }

            if ($char !== ',') {
                throw new JsonSyntaxFailure($this->offset, 'expected \',\' or \'}\' but found ' . $this->describe($this->offset));
            }

            ++$this->offset;
            $this->skipWhitespace();
        }
    }

    private function skipWhitespace(): void
    {
        $this->offset += strspn($this->text, self::WHITESPACE, $this->offset);
    }

    private function string(): void
    {
        $start = $this->offset;
        ++$this->offset;

        while (true) {
            $char = $this->text[$this->offset] ?? null;
            if ($char === null) {
                throw new JsonSyntaxFailure($start, 'this string is never closed');
            }

            if ($char === '"') {
                ++$this->offset;

                return;
            }

            if (ord($char) < 0x20) {
                throw new JsonSyntaxFailure($this->offset, 'a line break or control character inside a string (write \n instead)');
            }

            if ($char === '\\') {
                $escape = $this->text[$this->offset + 1] ?? '';
                if ($escape === 'u') {
                    if (preg_match('/^[0-9A-Fa-f]{4}$/D', substr($this->text, $this->offset + 2, 4)) !== 1) {
                        throw new JsonSyntaxFailure($this->offset, 'a \u escape needs four hex digits');
                    }

                    $this->offset += 6;

                    continue;
                }

                if ($escape === '' || !str_contains('"\\/bfnrt', $escape)) {
                    throw new JsonSyntaxFailure($this->offset, 'an invalid escape (a backslash must be written \\\\)');
                }

                $this->offset += 2;

                continue;
            }

            ++$this->offset;
        }
    }

    private function value(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new JsonSyntaxFailure($this->offset, 'nested too deeply');
        }

        $char = $this->text[$this->offset] ?? '';
        match (true) {
            $char === '{' => $this->object($depth),
            $char === '[' => $this->list($depth),
            $char === '"' => $this->string(),
            $char === '-' || ($char !== '' && ctype_digit($char)) => $this->number(),
            default => $this->word(),
        };
    }

    private function word(): void
    {
        foreach (['true', 'false', 'null'] as $word) {
            if (substr($this->text, $this->offset, strlen($word)) === $word) {
                $this->offset += strlen($word);

                return;
            }
        }

        $char = $this->text[$this->offset] ?? '';
        $hint = match (true) {
            $char === "'" => ' (strings need double quotes, not single)',
            $char === '}' || $char === ']' => ' (is there a comma after the last item? JSON does not allow one)',
            $char === '' => '',
            default => ' (text must be in "double quotes")',
        };

        throw new JsonSyntaxFailure($this->offset, 'expected a value but found ' . $this->describe($this->offset) . $hint);
    }
}
