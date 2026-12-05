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

namespace Uphptime\Notification\Channel;

// What a webhook URL has to look like. The problem is described without quoting the URL, which may carry a token.
final class WebhookUrl
{
    // Null when the URL is acceptable, otherwise what is wrong with it.
    public static function problem(string $url, bool $allowHttp): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return 'is not a valid absolute URL';
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($allowHttp && $scheme === 'http')) {
            return $scheme === 'http' ? 'must use https (set allow_http only for a receiver on a trusted network)' : 'must be an https URL';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'must not contain a user name or password; put credentials in a secret';
        }

        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return 'must not contain spaces or control characters';
        }

        return null;
    }
}
