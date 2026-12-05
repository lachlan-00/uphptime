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

use function DI\autowire;
use function DI\factory;

use Psr\Container\ContainerInterface;
use Uphptime\Config\Config;
use Uphptime\Support\AtomicWriter;
use Uphptime\Support\PathResolver;

// The secrets file is UPHPTIME_SECRETS_PATH if set, else the config's secrets_file (relative to the config file's directory), else secrets.json beside the config file.
return [
    ReportApiKeys::class => autowire(),
    SecretStore::class => factory(static function (ContainerInterface $c): SecretStore {
        $configDirectory = dirname($c->get('config.path'));
        $configured      = $c->get(Config::class)->secretsFile;
        $fromEnvironment = getenv('UPHPTIME_SECRETS_PATH');

        $path = is_string($fromEnvironment) && $fromEnvironment !== ''
            ? $fromEnvironment
            : PathResolver::resolve($configDirectory, $configured === '' ? 'secrets.json' : $configured);

        return new SecretStore($path, $c->get(AtomicWriter::class));
    }),
];
