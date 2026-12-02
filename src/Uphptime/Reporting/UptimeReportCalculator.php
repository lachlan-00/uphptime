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

namespace Uphptime\Reporting;

use Uphptime\Check\CheckOutcome;
use Uphptime\History\DailyRollup;
use Uphptime\History\HistoryRecord;
use Uphptime\History\HistoryRecordRole;
use Uphptime\Storage\HistoryRepositoryInterface;
use Uphptime\Storage\RollupRepositoryInterface;
use Uphptime\Support\ClockInterface;

/**
 * Computes day/month/range/overall uptime from closed rollups plus today's raw history.
 */
final class UptimeReportCalculator
{
    public function __construct(
        private readonly HistoryRepositoryInterface $historyRepository,
        private readonly RollupRepositoryInterface $rollupRepository,
        private readonly ClockInterface $clock,
        private readonly ConfirmedDowntimeCounter $confirmedDowntimeCounter = new ConfirmedDowntimeCounter(),
    ) {}

    // The first day with a closed rollup, or today when none exist yet.
    public function earliestDate(string $siteId): string
    {
        $dates = $this->rollupRepository->datesWithRollup($siteId);

        return $dates === [] ? $this->clock->now()->format('Y-m-d') : min($dates);
    }

    public function forDay(string $siteId, string $date): UptimeReport
    {
        $today = $this->clock->now()->format('Y-m-d');

        if ($date !== $today) {
            $rollup = $this->rollupRepository->read($siteId, $date);

            return $rollup instanceof \Uphptime\History\DailyRollup ? $this->fromRollups([$rollup]) : UptimeReport::empty();
        }

        return $this->fromRecords($this->historyRepository->readDay($siteId, $date));
    }

    public function forMonth(string $siteId, string $yearMonth): UptimeReport
    {
        $rollups = [];
        foreach ($this->rollupRepository->datesWithRollup($siteId) as $date) {
            if (str_starts_with($date, $yearMonth)) {
                $rollup = $this->rollupRepository->read($siteId, $date);
                if ($rollup instanceof \Uphptime\History\DailyRollup) {
                    $rollups[] = $rollup;
                }
            }
        }

        $today   = $this->clock->now()->format('Y-m-d');
        $records = str_starts_with($today, $yearMonth) ? $this->historyRepository->readDay($siteId, $today) : [];

        return $this->fromRollups($rollups)->merge($this->fromRecords($records));
    }

    // Inclusive of both $startDate and $endDate, each a whole calendar day (rollups are already day buckets).
    public function forRange(string $siteId, string $startDate, string $endDate): UptimeReport
    {
        $rollups = [];
        foreach ($this->rollupRepository->datesWithRollup($siteId) as $date) {
            if ($date >= $startDate && $date <= $endDate) {
                $rollup = $this->rollupRepository->read($siteId, $date);
                if ($rollup instanceof \Uphptime\History\DailyRollup) {
                    $rollups[] = $rollup;
                }
            }
        }

        $today   = $this->clock->now()->format('Y-m-d');
        $records = ($today >= $startDate && $today <= $endDate) ? $this->historyRepository->readDay($siteId, $today) : [];

        return $this->fromRollups($rollups)->merge($this->fromRecords($records));
    }

    // Since monitoring began: every closed rollup plus today's raw history.
    public function overall(string $siteId): UptimeReport
    {
        $rollups = [];
        foreach ($this->rollupRepository->datesWithRollup($siteId) as $date) {
            $rollup = $this->rollupRepository->read($siteId, $date);
            if ($rollup instanceof \Uphptime\History\DailyRollup) {
                $rollups[] = $rollup;
            }
        }

        $today = $this->clock->now()->format('Y-m-d');

        return $this->fromRollups($rollups)->merge($this->fromRecords($this->historyRepository->readDay($siteId, $today)));
    }

    /** @param HistoryRecord[] $records */
    private function fromRecords(array $records): UptimeReport
    {
        $pass        = 0;
        $fail        = 0;
        $unknown     = 0;
        $excluded    = 0;
        $selfSourced = 0;

        $allRecords = $records;

        // Only the primary outcome counts toward uptime; confirmation/canary/recheck/tie-break records are supplementary.
        $records = array_values(array_filter($records, static fn(HistoryRecord $record): bool => $record->role === HistoryRecordRole::Primary));

        foreach ($records as $record) {
            if ($record->excludedByMaintenance) {
                $excluded++;
            } elseif ($record->outcome === CheckOutcome::Pass) {
                $pass++;
            } elseif ($record->outcome === CheckOutcome::Error) {
                $unknown++;
            } elseif ($record->outcome === CheckOutcome::Fail) {
                $fail++;
            }

            if ($record->source === 'self') {
                $selfSourced++;
            }
        }

        return new UptimeReport(count($records), $pass, $fail, $unknown, $excluded, $selfSourced, $this->confirmedDowntimeCounter->count($allRecords));
    }

    /** @param DailyRollup[] $rollups */
    private function fromRollups(array $rollups): UptimeReport
    {
        $total       = 0;
        $pass        = 0;
        $fail        = 0;
        $unknown     = 0;
        $excluded    = 0;
        $selfSourced = 0;
        $confirmed   = 0;

        foreach ($rollups as $rollup) {
            $total += $rollup->checksTotal;
            $pass += $rollup->checksPass;
            $fail += $rollup->checksFail;
            $unknown += $rollup->checksUnknown;
            $excluded += $rollup->checksExcludedMaintenance;
            $selfSourced += $rollup->checksSelfSourced;
            $confirmed += $rollup->checksConfirmedDown;
        }

        return new UptimeReport($total, $pass, $fail, $unknown, $excluded, $selfSourced, $confirmed);
    }
}
