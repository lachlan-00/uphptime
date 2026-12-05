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

use Closure;
use Uphptime\Support\AtomicWriter;

/**
 * Reads secrets from one JSON file of name => string, falling back to the environment variable
 * UPHPTIME_SECRET_<NAME> for a name the file does not hold, so the file always wins. The file is refused if other
 * users could read or change it, and is rewritten atomically with owner-only permissions; a missing file is valid.
 */
final class SecretStore
{
    public const ENV_PREFIX = 'UPHPTIME_SECRET_';

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    /** @var array<string, string>|null */
    private ?array $cache = null;

    private readonly Closure $env;

    /** @param (callable(string): (string|false))|null $env looks up an environment variable; defaults to getenv() */
    public function __construct(
        private readonly string $path,
        private readonly AtomicWriter $writer,
        ?callable $env = null,
    ) {
        $this->env = $env === null ? static fn(string $name): string|false => getenv($name) : Closure::fromCallable($env);
    }

    private static function assertName(string $name): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new SecretFileException(sprintf('Secret name "%s" must be lowercase letters, digits and underscores, starting with a letter (64 characters at most).', $name));
        }
    }

    /** @return array<string, string> */
    private static function decode(string $contents, string $path): array
    {
        $decoded = json_decode($contents, true);
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new SecretFileException(sprintf('Secrets file is not a valid JSON object: %s', $path));
        }

        foreach ($decoded as $name => $value) {
            if (!is_string($value)) {
                throw new SecretFileException(sprintf('Secrets file value "%s" must be a string: %s', $name, $path));
            }
        }

        return $decoded;
    }

    // The secret from the file, else from the environment, else null; an empty value counts as unset.
    public function get(string $name): ?string
    {
        self::assertName($name);

        $fromFile = $this->values()[$name] ?? '';
        if ($fromFile !== '') {
            return $fromFile;
        }

        $fromEnv = ($this->env)(self::ENV_PREFIX . strtoupper($name));

        return is_string($fromEnv) && $fromEnv !== '' ? $fromEnv : null;
    }

    public function path(): string
    {
        return $this->path;
    }

    // Applies every change in one atomic write, so a reader never sees a half-applied set; null removes a name.
    /** @param array<string, string|null> $changes */
    public function update(array $changes): void
    {
        foreach (array_keys($changes) as $name) {
            self::assertName((string) $name);
        }

        $this->values();

        $existingMode = is_file($this->path) ? (fileperms($this->path) & 0777) : null;
        $previousMask = umask(0077);

        try {
            $this->writer->readModifyWrite($this->path, function (?string $current) use ($changes): string {
                $values = $current === null ? [] : self::decode($current, $this->path);

                foreach ($changes as $name => $value) {
                    if ($value === null) {
                        unset($values[$name]);
                    } else {
                        $values[$name] = $value;
                    }
                }

                ksort($values);

                return json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
            });
        } finally {
            umask($previousMask);
            $this->cache = null;
        }

        // A rewrite starts owner-only; keep any mode the operator chose (for example 0640 for the web server's group).
        if ($existingMode !== null) {
            @chmod($this->path, $existingMode);
        }
    }

    // Group-readable is allowed (the web server often runs as another user in the same group); anything others can read or write is not.
    private function assertPermissions(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            return;
        }

        $mode = fileperms($this->path);
        if ($mode === false || ($mode & 0027) === 0) {
            return;
        }

        throw new SecretFileException(sprintf('Secrets file %s is accessible by other users (mode %04o); run: chmod 600 %s', $this->path, $mode & 0777, $this->path));
    }

    /** @return array<string, string> */
    private function values(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        if (!is_file($this->path)) {
            return $this->cache = [];
        }

        $this->assertPermissions();

        $contents = is_readable($this->path) ? file_get_contents($this->path) : false;
        if ($contents === false) {
            throw new SecretFileException(sprintf('Unable to read secrets file: %s', $this->path));
        }

        return $this->cache = self::decode($contents, $this->path);
    }
}
