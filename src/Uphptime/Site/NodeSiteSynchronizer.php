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

namespace Uphptime\Site;

use DateTimeImmutable;
use Uphptime\Config\Config;
use Uphptime\Storage\PeerRepositoryInterface;
use Uphptime\Storage\SiteRepositoryInterface;
use Uphptime\Support\ClockInterface;

/**
 * Keeps one managed site per uPHPtime node (this node via `node_url`, plus every enabled peer with a base URL) in
 * the `uphptime-nodes` group, so the node health pool follows the peer list without manual `sites:add`.
 */
final class NodeSiteSynchronizer
{
    public const GROUP = 'uphptime-nodes';

    public const ID_PREFIX = 'node-';

    public function __construct(
        private readonly SiteRepositoryInterface $siteRepository,
        private readonly PeerRepositoryInterface $peerRepository,
        private readonly ClockInterface $clock,
        private readonly Config $config,
    ) {}

    public function sync(): void
    {
        $desired = $this->desired();
        $now     = $this->clock->now();

        foreach ($this->siteRepository->all() as $site) {
            if (str_starts_with($site->id, self::ID_PREFIX) && !isset($desired[$site->id])) {
                $this->siteRepository->remove($site->id);
            }
        }

        foreach ($desired as $id => $node) {
            $existing = $this->siteRepository->find($id);
            if (!$existing instanceof Site) {
                $this->siteRepository->save($this->newSite($id, $node['name'], $node['url'], $now));
            } elseif ($existing->name !== $node['name'] || $existing->url !== $node['url']) {
                $this->siteRepository->save($this->renamed($existing, $node['name'], $node['url']));
            }
        }
    }

    /** @return array<string, array{name: string, url: string}> */
    private function desired(): array
    {
        $desired = [];
        if ($this->config->nodeUrl !== '') {
            $desired[self::ID_PREFIX . 'self'] = ['name' => 'uPHPtime node (this node)', 'url' => $this->config->nodeUrl];
        }

        foreach ($this->peerRepository->all() as $peer) {
            if ($peer->enabled && $peer->baseUrl !== null && $peer->baseUrl !== '') {
                $desired[self::ID_PREFIX . $peer->id] = ['name' => 'uPHPtime node ' . $peer->label, 'url' => $peer->baseUrl];
            }
        }

        return $desired;
    }

    private function newSite(string $id, string $name, string $url, DateTimeImmutable $now): Site
    {
        return new Site(
            id: $id,
            name: $name,
            url: $url,
            host: null,
            port: null,
            checkType: CheckType::Http,
            keyword: null,
            keywordMode: null,
            checkIntervalSeconds: null,
            enabled: true,
            createdAt: $now,
            state: new SiteRuntimeState(SiteState::Unknown, 0, null, null, $now, null),
            groups: [self::GROUP],
        );
    }

    private function renamed(Site $site, string $name, string $url): Site
    {
        return new Site(
            $site->id,
            $name,
            $url,
            $site->host,
            $site->port,
            $site->checkType,
            $site->keyword,
            $site->keywordMode,
            $site->checkIntervalSeconds,
            $site->enabled,
            $site->createdAt,
            $site->state,
            $site->maintenanceWindows,
            $site->challengeDelivery,
            $site->groups,
            $site->scheduleIds,
        );
    }
}
