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

namespace Uphptime\Tests\Notification\Channel;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\Channel\WebhookChannelFactory;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\Http\SafeHttpPoster;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Pinger\BlockedRanges;
use Uphptime\Pinger\DefaultEgressPolicy;
use Uphptime\Pinger\PhpDnsResolver;
use Uphptime\Pinger\PreferredIpSelector;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Notification\Http\WebhookReceiverServer;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;
use Uphptime\Tests\Support\FakeNetworkStack;

// The whole chain over a real socket: events, dispatcher, webhook channel, signing, SafeHttpPoster, a local receiver.
final class WebhookEndToEndTest extends TestCase
{
    private static WebhookReceiverServer $server;
    private FakeClock $clock;
    private InMemoryDeliveryRepository $deliveries;
    private string $directory;
    private InMemoryEventRepository $events;

    public static function setUpBeforeClass(): void
    {
        self::$server = new WebhookReceiverServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    public function testAPrivateTargetIsRefusedUnlessTheRangeIsAllowed(): void
    {
        $dispatcher = $this->dispatcher('/status/200', allowedRanges: []);
        $dispatcher->run(30);
        $eventId = $this->down();

        $dispatcher->run(30);

        $found = $this->deliveries->find($eventId, 'oncall');
        self::assertSame(DeliveryStatus::Failed, $found?->status);
        self::assertStringContainsString('egress_allowed_ranges', (string) $found->lastError);
        self::assertSame([], self::$server->requests());
    }

    public function testAServerErrorIsRetriedAndARejectionIsFinal(): void
    {
        $dispatcher = $this->dispatcher('/status/500');
        $dispatcher->run(30);
        $failing = $this->down('site-a');
        $dispatcher->run(30);

        self::assertSame(DeliveryStatus::Failed, $this->deliveries->find($failing, 'oncall')?->status);
        self::assertSame('The webhook answered HTTP 500.', $this->deliveries->find($failing, 'oncall')?->lastError);

        $rejecting = $this->dispatcher('/status/400', 'rejecting');
        $rejecting->run(30);
        $rejected = $this->down('site-b');
        $rejecting->run(30);

        self::assertSame(DeliveryStatus::Dead, $this->deliveries->find($rejected, 'rejecting')?->status);
    }

    public function testASignedEventReachesTheReceiverAndTheSignatureVerifies(): void
    {
        $dispatcher = $this->dispatcher('/status/200');
        $dispatcher->run(30);
        $eventId = $this->down();

        $summary = $dispatcher->run(30);

        self::assertSame(1, $summary->sent);
        self::assertSame(DeliveryStatus::Sent, $this->deliveries->find($eventId, 'oncall')?->status);

        $request = self::$server->requests()[0];
        self::assertSame('POST', $request['method']);
        self::assertSame($eventId, json_decode($request['body'], true)['id']);
        self::assertSame((string) $eventId, $request['headers']['X-Uphptime-Event-Id']);

        // What a receiver does: recompute over "<timestamp>.<raw body>" and compare.
        $expected = 'sha256=' . hash_hmac('sha256', $request['headers']['X-Uphptime-Timestamp'] . '.' . $request['body'], 'shared-secret');
        self::assertTrue(hash_equals($expected, $request['headers']['X-Uphptime-Signature']));
    }

    public function testRetryAfterFromTheReceiverDelaysTheNextAttempt(): void
    {
        $dispatcher = $this->dispatcher('/status/429?retry_after=600');
        $dispatcher->run(30);
        $eventId = $this->down();

        $dispatcher->run(30);

        $found = $this->deliveries->find($eventId, 'oncall');
        self::assertSame(DeliveryStatus::Failed, $found?->status);
        self::assertSame($this->clock->now()->modify('+600 seconds')->format('c'), $found->nextAttemptAt->format('c'), 'the receiver asked for longer than the first retry delay');
    }

    protected function setUp(): void
    {
        self::$server->clearRequests();
        $this->clock      = new FakeClock('2026-01-01T00:00:00+00:00');
        $this->deliveries = new InMemoryDeliveryRepository();
        $this->events     = new InMemoryEventRepository();
        $this->directory  = sys_get_temp_dir() . '/uphptime-webhook-e2e-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory . '/secrets.json', json_encode(['hook_signing' => 'shared-secret']));
        chmod($this->directory . '/secrets.json', 0600);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    /** @param string[] $allowedRanges */
    private function dispatcher(string $path, string $channel = 'oncall', array $allowedRanges = ['127.0.0.0/8']): NotificationDispatcher
    {
        $secrets  = new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);
        $poster   = new SafeHttpPoster(new PhpDnsResolver(), new DefaultEgressPolicy(BlockedRanges::defaults(), $allowedRanges, [], []), new PreferredIpSelector(new FakeNetworkStack(false)), '');
        $factory  = new WebhookChannelFactory($secrets, $poster, $this->clock);
        $registry = new ChannelRegistry([$channel => ['type' => 'webhook', 'url' => self::$server->baseUrl() . $path, 'allow_http' => true, 'signing_secret' => 'hook_signing']], [$factory]);

        return new NotificationDispatcher($this->events, $this->deliveries, $registry, $this->clock, 5);
    }

    private function down(string $siteId = 'site-a'): int
    {
        return $this->events->append(new NotificationEvent(0, EventKind::Down, $siteId, 'Shop', ['prod'], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self'))->id;
    }
}
