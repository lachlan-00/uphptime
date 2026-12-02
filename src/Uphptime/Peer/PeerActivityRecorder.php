<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright uPHPtime contributors, 2026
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

namespace Uphptime\Peer;

use DateTimeImmutable;
use Uphptime\Check\CheckOutcome;
use Uphptime\Config\Config;
use Uphptime\History\HistoryRecord;
use Uphptime\History\HistoryRecordRole;
use Uphptime\Site\NodeSiteSynchronizer;
use Uphptime\Site\Site;
use Uphptime\Site\SiteStateMachine;
use Uphptime\Storage\HistoryRepositoryInterface;
use Uphptime\Storage\MaintenanceScheduleRepositoryInterface;
use Uphptime\Storage\SiteRepositoryInterface;
use Uphptime\Support\ClockInterface;

/**
 * A verified inbound request from a peer proves it is up, so it stands in for this node's own check of that peer's
 * managed node site: recorded as a pass for the interval, and the site is not due again until the next one.
 */
final class PeerActivityRecorder
{
    public const SOURCE = 'inbound';

    public function __construct(
        private readonly SiteRepositoryInterface $siteRepository,
        private readonly HistoryRepositoryInterface $historyRepository,
        private readonly MaintenanceScheduleRepositoryInterface $maintenanceScheduleRepository,
        private readonly SiteStateMachine $stateMachine,
        private readonly ClockInterface $clock,
        private readonly Config $config,
    ) {}

    public function record(Peer $peer): void
    {
        $site = $this->siteRepository->find(NodeSiteSynchronizer::ID_PREFIX . $peer->id);
        $now  = $this->clock->now();

        if (!$site instanceof Site || !$site->enabled || $site->state->nextDueAt > $now->modify(sprintf('+%d seconds', $this->config->checkDueGraceSeconds))) {
            return;
        }

        $newState = $this->stateMachine->apply($site->state, CheckOutcome::Pass, $now)
            ->withNextDueAt($this->nextDueAtAfter($site->state->nextDueAt, $now, $site->intervalSeconds($this->config->checkIntervalSeconds)));

        $this->historyRepository->append($site->id, new HistoryRecord(
            ts: $now,
            siteId: $site->id,
            checkType: $site->checkType,
            source: self::SOURCE,
            outcome: CheckOutcome::Pass,
            httpStatus: null,
            responseTimeMs: null,
            keywordMatched: null,
            error: null,
            stateBefore: $site->state->status,
            stateAfter: $newState->status,
            excludedByMaintenance: $site->isUnderMaintenanceAt($now, $this->maintenanceScheduleRepository->all()),
            role: HistoryRecordRole::Primary,
            peerId: $peer->id,
            peerLabel: $peer->label,
        ));
        $this->siteRepository->save($site->withState($newState));
    }

    private function nextDueAtAfter(DateTimeImmutable $previousDueAt, DateTimeImmutable $now, int $interval): DateTimeImmutable
    {
        $nextDueAt = $previousDueAt;

        do {
            $nextDueAt = $nextDueAt->modify(sprintf('+%d seconds', $interval));
        } while ($nextDueAt <= $now);

        return $nextDueAt;
    }
}
