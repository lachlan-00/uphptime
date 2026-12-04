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

namespace Uphptime\Tests\Api\Actions;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Uphptime\Api\Actions\EventFeedAction;
use Uphptime\Api\PullerAuthMiddleware;
use Uphptime\Config\Config;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Site\CheckType;
use Uphptime\Site\Site;
use Uphptime\Site\SiteRuntimeState;
use Uphptime\Site\SiteState;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Storage\InMemoryPullerRepository;
use Uphptime\Tests\Storage\InMemorySiteRepository;
use Uphptime\Tests\Support\FakeClock;

final class EventFeedActionTest extends TestCase
{
    private InMemoryEventRepository $events;
    private InMemoryPullerRepository $pullers;
    private InMemorySiteRepository $sites;

    /** @return array<string, array{array<string, string>, string}> */
    public static function invalidParameters(): array
    {
        return [
            'text after' => [['after' => 'abc'], 'invalid_after'],
            'negative after' => [['after' => '-1'], 'invalid_after'],
            'text limit' => [['limit' => 'many'], 'invalid_limit'],
            'zero limit' => [['limit' => '0'], 'invalid_limit'],
        ];
    }

    public function testACursorAheadOfTheNewestEventRestartsTheFeed(): void
    {
        $this->seed(2);

        $body = $this->decoded($this->call($this->puller(), ['after' => '50']));

        self::assertTrue($body['cursor_reset']);
        self::assertSame([1, 2], array_column($body['events'], 'id'));
    }

    public function testALargeLimitIsCappedRatherThanRejected(): void
    {
        $this->seed(1);

        self::assertSame(200, $this->call($this->puller(), ['limit' => '99999'])->getStatusCode());
    }

    public function testAnEmptyFeedKeepsTheCursor(): void
    {
        $body = $this->decoded($this->call($this->puller(), ['after' => '0']));

        self::assertSame([], $body['events']);
        self::assertSame(0, $body['next_after']);
        self::assertFalse($body['cursor_reset']);
    }

    public function testAppliesThePullersGroupAndKindFiltersButStillAdvancesPastHiddenEvents(): void
    {
        $this->append(EventKind::Down, 'a', ['staging']);
        $this->append(EventKind::Down, 'b', ['prod']);
        $this->append(EventKind::Recovered, 'b', ['prod']);
        $this->append(EventKind::Down, 'c', ['staging']);

        $body = $this->decoded($this->call($this->puller(groups: ['prod'], kinds: [EventKind::Down])));

        self::assertSame([2], array_column($body['events'], 'id'));
        self::assertSame(4, $body['next_after']);
        self::assertFalse($body['has_more']);
        self::assertSame(4, $body['latest_id']);
    }

    public function testPagesWithLimitAndReportsMore(): void
    {
        $this->seed(5);

        $body = $this->decoded($this->call($this->puller(), ['limit' => '2']));

        self::assertSame([1, 2], array_column($body['events'], 'id'));
        self::assertSame(2, $body['next_after']);
        self::assertTrue($body['has_more']);
    }

    public function testRecordsThePollWithTheCursorTheClientReportedAsHandled(): void
    {
        $this->seed(3);
        $puller = $this->puller();

        $this->call($puller, ['after' => '2']);

        $stored = $this->pullers->find('runbook');
        self::assertNotNull($stored);
        self::assertSame(2, $stored->lastCursor);
        self::assertSame('k1', $stored->lastKeyId);
        self::assertEquals(new DateTimeImmutable('2026-01-02T00:00:00+00:00'), $stored->lastSeenAt);
    }

    /** @dataProvider invalidParameters */
    public function testRejectsNonNumericOrZeroParameters(array $query, string $error): void
    {
        $response = $this->call($this->puller(), $query);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame($error, $this->decoded($response)['error']);
    }

    public function testResponsesAreNotCacheable(): void
    {
        self::assertSame('no-store', $this->call($this->puller())->getHeaderLine('Cache-Control'));
    }

    public function testReturnsEventsAfterTheCursorOldestFirstWithTheNextCursor(): void
    {
        $this->seed(3);

        $body = $this->decoded($this->call($this->puller(), ['after' => '1']));

        self::assertSame([2, 3], array_column($body['events'], 'id'));
        self::assertSame(3, $body['next_after']);
        self::assertSame(3, $body['latest_id']);
        self::assertFalse($body['has_more']);
        self::assertFalse($body['cursor_reset']);
        self::assertSame('2026-01-02T00:00:00+00:00', $body['node_time']);
    }

    public function testStatusLastCheckIsNullWhenNothingHasBeenChecked(): void
    {
        self::assertNull($this->decoded($this->call($this->puller()))['status']['last_check_at']);
    }

    public function testStatusReportsTheNewestCheckOfAnEnabledSiteAndTheIntervals(): void
    {
        $this->sites->save($this->site('a', '2026-01-01T23:50:00+00:00', true));
        $this->sites->save($this->site('b', '2026-01-01T23:58:00+00:00', true));
        $this->sites->save($this->site('c', '2026-01-02T00:00:00+00:00', false));

        $status = $this->decoded($this->call($this->puller()))['status'];

        self::assertSame('2026-01-01T23:58:00+00:00', $status['last_check_at']);
        self::assertSame(300, $status['check_interval_seconds']);
        self::assertSame(900, $status['stale_after_seconds']);
    }

    public function testWithoutAnAuthenticatedPullerTheAnswerIsUnauthorized(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/events/v1/feed');

        self::assertSame(401, $this->action()->handle($request)->getStatusCode());
    }

    protected function setUp(): void
    {
        $this->events  = new InMemoryEventRepository();
        $this->pullers = new InMemoryPullerRepository();
        $this->sites   = new InMemorySiteRepository();
    }

    private function action(): EventFeedAction
    {
        return new EventFeedAction($this->events, $this->pullers, $this->sites, new FakeClock('2026-01-02T00:00:00+00:00'), new Config('data', 300, 90, 10, 240, 900, 'uphptime-test', 'UTC'), new ResponseFactory());
    }

    /** @param string[] $groups */
    private function append(EventKind $kind, string $siteId, array $groups): void
    {
        $this->events->append(new NotificationEvent(0, $kind, $siteId, strtoupper($siteId), $groups, new DateTimeImmutable('2026-01-01T12:00:00+00:00'), null, null, null, 'self'));
    }

    /** @param array<string, string> $query */
    private function call(Puller $puller, array $query = []): ResponseInterface
    {
        $this->pullers->save($puller);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/events/v1/feed')
            ->withQueryParams($query)
            ->withAttribute(PullerAuthMiddleware::ATTRIBUTE_PULLER, $puller)
            ->withAttribute(PullerAuthMiddleware::ATTRIBUTE_KEY_ID, 'k1');

        return $this->action()->handle($request);
    }

    /** @return array<string, mixed> */
    private function decoded(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param string[] $groups
     * @param EventKind[] $kinds
     */
    private function puller(array $groups = [], array $kinds = []): Puller
    {
        return new Puller('runbook', 'Runbook', true, [Puller::SCOPE_EVENTS_READ], $groups, $kinds, null, [new PullerKey('k1', str_repeat('0', 64), true, new DateTimeImmutable('2026-01-01T00:00:00+00:00'))]);
    }

    private function seed(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->append(EventKind::Down, 'a', []);
        }
    }

    private function site(string $id, string $lastCheckedAt, bool $enabled): Site
    {
        $created = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        return new Site($id, $id, 'https://example.test/', null, null, CheckType::Http, null, null, null, $enabled, $created, new SiteRuntimeState(SiteState::Up, 0, null, new DateTimeImmutable($lastCheckedAt), $created, null));
    }
}
