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

namespace Uphptime\Tests\Site;

use PHPUnit\Framework\TestCase;
use Uphptime\Config\Config;
use Uphptime\Peer\Peer;
use Uphptime\Site\NodeSiteSynchronizer;
use Uphptime\Tests\Storage\InMemoryPeerRepository;
use Uphptime\Tests\Storage\InMemorySiteRepository;
use Uphptime\Tests\Support\FakeClock;

final class NodeSiteSynchronizerTest extends TestCase
{
    public function testAddsThisNodeAndEveryEnabledPeerToTheNodesGroup(): void
    {
        $sites = new InMemorySiteRepository();
        $peers = new InMemoryPeerRepository();
        $peers->save($this->peer('b', 'https://b.test/', true));
        $peers->save($this->peer('off', 'https://off.test/', false));
        $peers->save($this->peer('nourl', null, true));

        $this->synchronizer($sites, $peers, 'https://a.test/')->sync();

        $ids = array_map(static fn($site): string => $site->id, $sites->all());
        sort($ids);
        self::assertSame(['node-b', 'node-self'], $ids);
        foreach ($sites->all() as $site) {
            self::assertSame([NodeSiteSynchronizer::GROUP], $site->groups);
        }

        self::assertSame('https://a.test/', $sites->find('node-self')?->url);
    }

    public function testFollowsPeerUrlChangesAndRemovesDroppedPeers(): void
    {
        $sites = new InMemorySiteRepository();
        $peers = new InMemoryPeerRepository();
        $peers->save($this->peer('b', 'https://b.test/', true));
        $peers->save($this->peer('c', 'https://c.test/', true));

        $sync = $this->synchronizer($sites, $peers, '');
        $sync->sync();

        $peers->save($this->peer('b', 'https://b2.test/', true));
        $peers->remove('c');

        $sync->sync();

        self::assertSame('https://b2.test/', $sites->find('node-b')?->url);
        self::assertNotInstanceOf(\Uphptime\Site\Site::class, $sites->find('node-c'));
    }

    public function testNeverTouchesSitesItDoesNotManage(): void
    {
        $sites = new InMemorySiteRepository();
        $sync  = $this->synchronizer($sites, new InMemoryPeerRepository(), 'https://a.test/');
        $sync->sync();

        $manual = $sites->find('node-self');
        self::assertNotNull($manual);

        $sites->save(new \Uphptime\Site\Site('manual1', 'manual', 'https://m.test/', null, null, \Uphptime\Site\CheckType::Http, null, null, null, true, $manual->createdAt, $manual->state));
        $sync->sync();

        self::assertNotInstanceOf(\Uphptime\Site\Site::class, null);
        self::assertSame('manual', $sites->find('manual1')?->name);
    }

    public function testRunningTwiceKeepsStateAndDoesNotDuplicate(): void
    {
        $sites = new InMemorySiteRepository();
        $peers = new InMemoryPeerRepository();
        $peers->save($this->peer('b', 'https://b.test/', true));

        $sync = $this->synchronizer($sites, $peers, 'https://a.test/');

        $sync->sync();

        $created = $sites->find('node-b')?->createdAt;
        $sync->sync();

        self::assertCount(2, $sites->all());
        self::assertEquals($created, $sites->find('node-b')?->createdAt);
    }

    public function testSkipsThisNodeWithoutANodeUrl(): void
    {
        $sites = new InMemorySiteRepository();

        $this->synchronizer($sites, new InMemoryPeerRepository(), '')->sync();

        self::assertSame([], $sites->all());
    }

    private function peer(string $id, ?string $baseUrl, bool $enabled): Peer
    {
        return new Peer($id, $id, $baseUrl, $enabled, true, null, [], []);
    }

    private function synchronizer(InMemorySiteRepository $sites, InMemoryPeerRepository $peers, string $nodeUrl): NodeSiteSynchronizer
    {
        return new NodeSiteSynchronizer($sites, $peers, new FakeClock('2026-01-01T00:00:00+00:00'), new Config('data', 300, 90, 10, 240, 900, 'uphptime-test', 'UTC', nodeUrl: $nodeUrl));
    }
}
