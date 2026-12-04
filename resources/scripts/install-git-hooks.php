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

// Keeps .git/hooks/pre-commit in sync with the tracked copy; never fatal, a packaged release has no .git directory.
try {
    $root     = dirname(__DIR__, 2);
    $source   = $root . '/resources/git-hooks/pre-commit';
    $hooksDir = $root . '/.git/hooks';

    if (!is_dir($root . '/.git') || !is_file($source)) {
        exit;
    }

    if (!is_dir($hooksDir) && !mkdir($hooksDir, 0755, true) && !is_dir($hooksDir)) {
        exit;
    }

    if (copy($source, $hooksDir . '/pre-commit')) {
        chmod($hooksDir . '/pre-commit', 0755);
    }
} catch (Throwable) {
    // best-effort only; a contributor can still commit without the hook installed
}
