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

namespace Uphptime\Tests\Storage;

use DateTimeImmutable;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Storage\PullerRepositoryInterface;

// Behaviour every PullerRepositoryInterface implementation must share; the using class supplies a fresh, empty repository.
trait PullerRepositoryContractTests
{
    public function testASaveFromAStaleReadNeverClobbersLastSeenOrKeyUsage(): void
    {
        $repository = $this->repository();
        $repository->save($this->puller('a', ['aaaaaaaaaaaa']));
        $stale = $repository->find('a');
        self::assertNotNull($stale);

        $repository->recordSeen('a', 'aaaaaaaaaaaa', new DateTimeImmutable('2026-02-01T10:00:00+00:00'), 7);
        $repository->save($stale->withSettings('Renamed', false, ['prod'], [], 5));

        $found = $repository->find('a');

        self::assertNotNull($found);
        self::assertSame('Renamed', $found->label);
        self::assertFalse($found->enabled);
        self::assertSame(['prod'], $found->groups);
        self::assertSame(5, $found->rateLimitPerMinute);
        self::assertSame(7, $found->lastCursor);
        self::assertSame('2026-02-01T10:00:00+00:00', $found->lastSeenAt?->format('c'));
        self::assertSame('2026-02-01T10:00:00+00:00', $found->findKey('aaaaaaaaaaaa')?->lastUsedAt?->format('c'));
    }

    public function testFindByKeyIdReturnsThePullerAndTheMatchingKey(): void
    {
        $repository = $this->repository();
        $repository->save($this->puller('a', ['aaaaaaaaaaaa']));
        $repository->save($this->puller('b', ['bbbbbbbbbbbb', 'cccccccccccc']));

        $found = $repository->findByKeyId('cccccccccccc');

        self::assertNotNull($found);
        self::assertSame('b', $found['puller']->id);
        self::assertSame('cccccccccccc', $found['key']->keyId);
        self::assertNull($repository->findByKeyId('dddddddddddd'));
    }

    public function testRecordSeenForAnUnknownPullerChangesNothing(): void
    {
        $repository = $this->repository();
        $repository->save($this->puller('a', ['aaaaaaaaaaaa']));

        $repository->recordSeen('missing', 'aaaaaaaaaaaa', $this->now(), 5);

        self::assertNull($repository->find('a')?->lastSeenAt);
    }

    public function testRecordSeenStampsThePullerAndOnlyTheKeyUsed(): void
    {
        $repository = $this->repository();
        $repository->save($this->puller('a', ['aaaaaaaaaaaa', 'bbbbbbbbbbbb']));

        $repository->recordSeen('a', 'bbbbbbbbbbbb', new DateTimeImmutable('2026-02-01T10:00:00+00:00'), 42);

        $found = $repository->find('a');

        self::assertNotNull($found);
        self::assertSame('2026-02-01T10:00:00+00:00', $found->lastSeenAt?->format('c'));
        self::assertSame(42, $found->lastCursor);
        self::assertSame('bbbbbbbbbbbb', $found->lastKeyId);
        self::assertNull($found->findKey('aaaaaaaaaaaa')?->lastUsedAt);
        self::assertSame('2026-02-01T10:00:00+00:00', $found->findKey('bbbbbbbbbbbb')?->lastUsedAt?->format('c'));
    }

    public function testSaveDropsRemovedKeysAndKeepsTheOthersUsage(): void
    {
        $repository = $this->repository();
        $repository->save($this->puller('a', ['aaaaaaaaaaaa', 'bbbbbbbbbbbb']));
        $repository->recordSeen('a', 'bbbbbbbbbbbb', new DateTimeImmutable('2026-02-01T10:00:00+00:00'), 1);

        $current = $repository->find('a');
        self::assertNotNull($current);
        $repository->save($current->withKeys([new PullerKey('bbbbbbbbbbbb', 'hash-bbbbbbbbbbbb', true, $this->now(), new DateTimeImmutable('2027-01-01T00:00:00+00:00')), new PullerKey('eeeeeeeeeeee', 'hash-e', true, $this->now())]));

        $found = $repository->find('a');

        self::assertNotNull($found);
        self::assertNull($found->findKey('aaaaaaaaaaaa'));
        self::assertNull($repository->findByKeyId('aaaaaaaaaaaa'));
        self::assertNotNull($found->findKey('eeeeeeeeeeee'));
        self::assertSame('2027-01-01T00:00:00+00:00', $found->findKey('bbbbbbbbbbbb')?->expiresAt?->format('c'));
        self::assertSame('2026-02-01T10:00:00+00:00', $found->findKey('bbbbbbbbbbbb')?->lastUsedAt?->format('c'));
    }

    public function testSaveFindAllAndRemoveRoundTripEveryField(): void
    {
        $repository = $this->repository();
        $expires    = new DateTimeImmutable('2027-01-01T00:00:00+00:00');
        $repository->save(new Puller('runbook', 'Azure runbook', true, [Puller::SCOPE_EVENTS_READ], ['prod', 'web'], [EventKind::Down], 30, [
            new PullerKey('aaaaaaaaaaaa', 'hash-a', true, $this->now(), $expires),
            new PullerKey('bbbbbbbbbbbb', 'hash-b', false, $this->now()),
        ]));
        $repository->save(new Puller('other', 'Other', false, [], [], [], null, []));

        $found = $repository->find('runbook');

        self::assertNotNull($found);
        self::assertSame('Azure runbook', $found->label);
        self::assertTrue($found->enabled);
        self::assertSame([Puller::SCOPE_EVENTS_READ], $found->scopes);
        self::assertSame(['prod', 'web'], $found->groups);
        self::assertSame([EventKind::Down], $found->eventKinds);
        self::assertSame(30, $found->rateLimitPerMinute);
        self::assertNull($found->lastSeenAt);
        self::assertCount(2, $found->keys);
        self::assertSame('hash-a', $found->keys[0]->secretHash);
        self::assertSame($expires->format('c'), $found->keys[0]->expiresAt?->format('c'));
        self::assertFalse($found->keys[1]->enabled);
        self::assertNull($found->keys[1]->expiresAt);
        self::assertCount(2, $repository->all());

        $repository->remove('runbook');

        self::assertNull($repository->find('runbook'));
        self::assertNull($repository->findByKeyId('aaaaaaaaaaaa'));
        self::assertCount(1, $repository->all());
    }

    abstract protected function repository(): PullerRepositoryInterface;

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01T00:00:00+00:00');
    }

    /** @param string[] $keyIds */
    private function puller(string $id, array $keyIds): Puller
    {
        return new Puller(
            $id,
            'Puller ' . $id,
            true,
            [Puller::SCOPE_EVENTS_READ],
            [],
            [],
            null,
            array_map(fn(string $keyId): PullerKey => new PullerKey($keyId, 'hash-' . $keyId, true, $this->now()), $keyIds),
        );
    }
}
