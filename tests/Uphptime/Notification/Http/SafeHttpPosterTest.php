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

namespace Uphptime\Tests\Notification\Http;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Uphptime\Notification\Http\SafeHttpPoster;
use Uphptime\Pinger\BlockedRanges;
use Uphptime\Pinger\DefaultEgressPolicy;
use Uphptime\Pinger\DnsResolverInterface;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Pinger\PhpDnsResolver;
use Uphptime\Pinger\PreferredIpSelector;
use Uphptime\Tests\Support\FakeDnsResolver;
use Uphptime\Tests\Support\FakeNetworkStack;
use Uphptime\Version;

// Real HTTP against a local receiver; 127.0.0.0/8 is allowed by the egress policy only where a test says so.
final class SafeHttpPosterTest extends TestCase
{
    private static WebhookReceiverServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new WebhookReceiverServer();
    }

    /** @return array<string, array{int}> */
    public static function statuses(): array
    {
        return ['200' => [200], '204' => [204], '400' => [400], '404' => [404], '429' => [429], '500' => [500], '503' => [503]];
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    public function testAHostnameIsResolvedOnceAndTheConnectionIsPinnedToThatAddress(): void
    {
        $resolver = new FakeDnsResolver(['receiver.test' => ['127.0.0.1']]);

        $result = $this->poster(true, $resolver)->post(sprintf('http://receiver.test:%d/status/200', self::$server->port()), [], '{}', 5.0);

        self::assertSame(200, $result->statusCode);
        self::assertSame(1, $resolver->callCountFor('receiver.test'));
        self::assertCount(1, self::$server->requests());
    }

    public function testANameThatResolvesToABlockedAddressIsRefused(): void
    {
        $resolver = new FakeDnsResolver(['receiver.test' => ['10.1.2.3']]);

        $this->expectException(EgressPolicyException::class);

        $this->poster(false, $resolver)->post('https://receiver.test/hook', [], '{}', 5.0);
    }

    public function testAnUnparsableUrlFails(): void
    {
        $this->expectException(RuntimeException::class);

        $this->poster(true)->post('not a url', [], '{}', 2.0);
    }

    public function testAnUnresolvableHostFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('could not be resolved');

        $this->poster(true, new FakeDnsResolver([]))->post('https://nowhere.test/hook', [], '{}', 5.0);
    }

    public function testASlowReceiverTimesOut(): void
    {
        $started = microtime(true);

        try {
            $this->poster(true)->post(self::$server->baseUrl() . '/slow', [], '{}', 1.0);
            self::fail('Expected a timeout.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('Timeout', $runtimeException->getMessage());
        }

        self::assertLessThan(3.0, microtime(true) - $started);
    }

    public function testATransportFailureNeverEchoesTheUrl(): void
    {
        try {
            $this->poster(true)->post('http://127.0.0.1:1/hook?sig=TOP-SECRET-TOKEN', [], '{}', 2.0);
            self::fail('Expected the connection to fail.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringStartsWith('The webhook request failed: ', $runtimeException->getMessage());
            self::assertStringNotContainsString('TOP-SECRET-TOKEN', $runtimeException->getMessage());
        }
    }

    public function testNeverFollowsARedirect(): void
    {
        $result = $this->poster(true)->post(self::$server->baseUrl() . '/status/302?location=' . rawurlencode('/status/200'), [], '{}', 5.0);

        self::assertSame(302, $result->statusCode);
        self::assertCount(1, self::$server->requests(), 'the Location was not requested');
    }

    public function testOnlyHttpAndHttpsAreSpoken(): void
    {
        $this->expectException(RuntimeException::class);

        $this->poster(true)->post(sprintf('ftp://127.0.0.1:%d/hook', self::$server->port()), [], '{}', 2.0);
    }

    public function testPostsTheBodyAndHeadersAndReportsTheStatus(): void
    {
        $result = $this->poster(true)->post(self::$server->baseUrl() . '/status/200', ['Content-Type: application/json', 'X-Uphptime-Event-Id: 42'], '{"id":42}', 5.0);

        self::assertSame(200, $result->statusCode);
        self::assertNull($result->retryAfterSeconds);
        $request = self::$server->requests()[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('{"id":42}', $request['body']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertSame('42', $request['headers']['X-Uphptime-Event-Id']);
        self::assertSame(Version::USER_AGENT, $request['headers']['User-Agent']);
    }

    public function testReadsRetryAfterAsSecondsOrAsADate(): void
    {
        $poster = $this->poster(true);

        self::assertSame(120, $poster->post(self::$server->baseUrl() . '/status/429?retry_after=120', [], '{}', 5.0)->retryAfterSeconds);

        $date    = gmdate('D, d M Y H:i:s', time() + 90) . ' GMT';
        $seconds = $poster->post(self::$server->baseUrl() . '/status/429?retry_after=' . rawurlencode($date), [], '{}', 5.0)->retryAfterSeconds;
        self::assertGreaterThanOrEqual(85, $seconds);
        self::assertLessThanOrEqual(90, $seconds);

        self::assertSame(0, $poster->post(self::$server->baseUrl() . '/status/429?retry_after=' . rawurlencode('Mon, 01 Jan 2001 00:00:00 GMT'), [], '{}', 5.0)->retryAfterSeconds);
        self::assertNull($poster->post(self::$server->baseUrl() . '/status/429?retry_after=soon', [], '{}', 5.0)->retryAfterSeconds);
        self::assertSame(86_400, $poster->post(self::$server->baseUrl() . '/status/429?retry_after=999999999', [], '{}', 5.0)->retryAfterSeconds);
    }

    public function testRefusesAnAddressTheEgressPolicyBlocksWithoutConnecting(): void
    {
        try {
            $this->poster(false)->post(self::$server->baseUrl() . '/status/200', [], '{}', 5.0);
            self::fail('Expected the egress policy to refuse the target.');
        } catch (EgressPolicyException $egressPolicyException) {
            self::assertStringContainsString('egress_allowed_ranges', $egressPolicyException->getMessage());
        }

        self::assertSame([], self::$server->requests());
    }

    /** @dataProvider statuses */
    public function testReportsWhateverStatusTheReceiverAnswers(int $status): void
    {
        self::assertSame($status, $this->poster(true)->post(self::$server->baseUrl() . '/status/' . $status, [], '{}', 5.0)->statusCode);
    }

    public function testTheResponseBodyIsReturnedButCapped(): void
    {
        $small = $this->poster(true)->post(sprintf('http://127.0.0.1:%d/status/200', self::$server->port()), [], '{}', 5.0);
        self::assertSame('a short body', $small->body);

        $big = $this->poster(true)->post(sprintf('http://127.0.0.1:%d/big', self::$server->port()), [], '{}', 5.0);
        self::assertSame(SafeHttpPoster::MAX_BODY_BYTES, strlen($big->body));
    }

    protected function setUp(): void
    {
        self::$server->clearRequests();
    }

    private function poster(bool $allowLoopback, ?DnsResolverInterface $resolver = null): SafeHttpPoster
    {
        $policy = new DefaultEgressPolicy(BlockedRanges::defaults(), $allowLoopback ? ['127.0.0.0/8'] : [], [], []);

        return new SafeHttpPoster($resolver ?? new PhpDnsResolver(), $policy, new PreferredIpSelector(new FakeNetworkStack(false)), '');
    }
}
