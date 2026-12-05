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

use InvalidArgumentException;
use Uphptime\Cli\ArgvOptions;
use Uphptime\Cli\CommandInterface;
use Uphptime\Cli\ConsoleOutputInterface;
use Uphptime\Secret\ReportApiKeys;
use Uphptime\Secret\SecretFileException;

// Sets a new report API key (also the first one) and prints it once; the node keeps only its hash, and the old key works for --overlap-hours (default 24, 0 to cut it off now).
final class ReportKeyRotateCommand implements CommandInterface
{
    private const DEFAULT_OVERLAP_HOURS = 24;

    public function __construct(
        private readonly ReportApiKeys $reportApiKeys,
        private readonly ConsoleOutputInterface $output,
    ) {}

    public function run(array $args): int
    {
        $options = ArgvOptions::parse($args);

        try {
            $overlap = $options['overlap-hours'] ?? (string) self::DEFAULT_OVERLAP_HOURS;
            if (preg_match('/^\d{1,4}$/D', $overlap) !== 1) {
                throw new InvalidArgumentException('--overlap-hours must be a whole number of hours between 0 and 9999.');
            }

            $rotated = $this->reportApiKeys->rotate((int) $overlap);
        } catch (InvalidArgumentException|SecretFileException $exception) {
            $this->output->writeErrorLine(json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR));

            return 1;
        }

        $result = [
            'key' => $rotated['key'],
            'note' => 'Shown once; store it where the report client reads it (for example REPORT_API_KEY). The node keeps only its hash.',
            'previous_key_expires_at' => $rotated['previousExpiresAt']?->format(DATE_ATOM),
        ];

        if ($rotated['legacyConfigKeyIgnored']) {
            $result['warning'] = 'report_api_key in node.json is now ignored; remove it from the file.';
        }

        $this->output->writeLine(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 0;
    }
}
