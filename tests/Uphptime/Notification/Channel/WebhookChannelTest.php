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
use RuntimeException;
use Uphptime\Notification\Channel\WebhookChannel;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\Http\HttpPostResult;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Notification\Http\FakeHttpPoster;
use Uphptime\Tests\Support\FakeClock;

final class WebhookChannelTest extends TestCase
{
    private FakeClock $clock;
    private string $directory;
    private FakeHttpPoster $poster;

    /** @return array<string, array{int}> */
    public static function acceptedStatuses(): array
    {
        return ['200' => [200], '201' => [201], '204' => [204], '299' => [299]];
    }

    /** @return array<string, array{string, string}> */
    public static function badSecretUrls(): array
    {
        return [
            'plain http' => ['http://hooks.example.com/x?sig=TOP-SECRET-TOKEN', 'must use https'],
            'ftp' => ['ftp://hooks.example.com/x?sig=TOP-SECRET-TOKEN', 'https'],
            'user info' => ['https://user:TOP-SECRET-TOKEN@hooks.example.com/x', 'user name or password'],
            'no host' => ['https:///x?sig=TOP-SECRET-TOKEN', 'valid absolute URL'],
            'relative' => ['/x?sig=TOP-SECRET-TOKEN', 'valid absolute URL'],
            'space' => ['https://hooks.example.com/x y?sig=TOP-SECRET-TOKEN', 'spaces'],
        ];
    }

    /** @return array<string, array{int}> */
    public static function finalStatuses(): array
    {
        return ['400' => [400], '401' => [401], '403' => [403], '404' => [404], '410' => [410], '422' => [422]];
    }

    /** @return array<string, array{int}> */
    public static function redirectStatuses(): array
    {
        return ['301' => [301], '302' => [302], '307' => [307], '308' => [308]];
    }

    /** @return array<string, array{int}> */
    public static function retryableStatuses(): array
    {
        return ['request timeout' => [408], 'too many requests' => [429], '500' => [500], '502' => [502], '503' => [503], '504' => [504], 'informational' => [100]];
    }

    public function testABlockedTargetIsReportedAndRetriedSoAFixInConfigCanStillDeliver(): void
    {
        $this->poster->answer(new EgressPolicyException('The webhook host "hooks.example.com" resolves to an address the egress policy blocks (see egress_allowed_ranges).'));

        try {
            $this->channel()->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
            self::assertStringContainsString('egress_allowed_ranges', $deliveryFailedException->getMessage());
        }
    }

    public function testAMissingSigningSecretFailsWithoutSending(): void
    {
        try {
            $this->channel(signingSecret: 'hook_signing')->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('Secret "hook_signing" is not set.', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertSame([], $this->poster->requests);
    }

    public function testAMissingUrlSecretFailsWithoutSending(): void
    {
        $this->expectException(DeliveryFailedException::class);
        $this->expectExceptionMessage('Secret "flow_url" is not set.');

        try {
            $this->channel(url: null, urlSecret: 'flow_url')->send($this->event(), 10);
        } finally {
            self::assertSame([], $this->poster->requests);
        }
    }

    public function testAMovedTimestampBreaksTheSignature(): void
    {
        $this->writeSecrets(['hook_signing' => 'shared-secret']);
        $this->channel(signingSecret: 'hook_signing')->send($this->event(), 10);
        $this->clock->advance('+10 minutes');
        $this->channel(signingSecret: 'hook_signing')->send($this->event(), 10);

        self::assertNotSame($this->poster->header(0, 'X-Uphptime-Signature'), $this->poster->header(1, 'X-Uphptime-Signature'));
    }

    /** @dataProvider acceptedStatuses */
    public function testAnyTwoHundredIsDelivered(int $status): void
    {
        $this->poster->answer(new HttpPostResult($status));

        $this->channel()->send($this->event(), 10);

        $this->addToAssertionCount(1);
    }

    /** @dataProvider redirectStatuses */
    public function testARedirectIsFinalAndTellsYouToUpdateTheUrl(int $status): void
    {
        $this->poster->answer(new HttpPostResult($status));

        try {
            $this->channel()->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertFalse($deliveryFailedException->retryable);
            self::assertStringContainsString('redirects are not followed', $deliveryFailedException->getMessage());
        }
    }

    public function testATransportFailureIsRetried(): void
    {
        $this->poster->answer(new RuntimeException('The webhook request failed: Connection refused.'));

        try {
            $this->channel()->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
            self::assertSame('The webhook request failed: Connection refused.', $deliveryFailedException->getMessage());
        }
    }

    /** @dataProvider badSecretUrls */
    public function testAUrlFromASecretIsCheckedWhenUsedWithoutQuotingIt(string $url, string $problem): void
    {
        $this->writeSecrets(['flow_url' => $url]);

        try {
            $this->channel(url: null, urlSecret: 'flow_url')->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString($problem, $deliveryFailedException->getMessage());
            self::assertStringNotContainsString('TOP-SECRET-TOKEN', $deliveryFailedException->getMessage());
        }

        self::assertSame([], $this->poster->requests);
    }

    /** @dataProvider finalStatuses */
    public function testOtherClientErrorsAreFinal(int $status): void
    {
        $this->poster->answer(new HttpPostResult($status));

        try {
            $this->channel()->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertFalse($deliveryFailedException->retryable);
            self::assertStringContainsString((string) $status, $deliveryFailedException->getMessage());
        }
    }

    public function testPlainHttpIsAllowedOnlyWhenAskedFor(): void
    {
        $this->writeSecrets(['flow_url' => 'http://hooks.internal/x']);

        $this->channel(url: null, urlSecret: 'flow_url', allowHttp: true)->send($this->event(), 10);

        self::assertSame('http://hooks.internal/x', $this->poster->requests[0]['url']);
    }

    public function testPostsTheEventJsonWithIdAndTimestampHeaders(): void
    {
        $this->channel()->send($this->event(), 10);

        self::assertCount(1, $this->poster->requests);
        self::assertSame('https://hooks.example.com/uphptime', $this->poster->requests[0]['url']);
        self::assertSame($this->event()->toArray(), json_decode($this->poster->requests[0]['body'], true));
        self::assertSame('application/json', $this->poster->header(0, 'Content-Type'));
        self::assertSame('42', $this->poster->header(0, 'X-Uphptime-Event-Id'));
        self::assertSame((string) $this->clock->now()->getTimestamp(), $this->poster->header(0, 'X-Uphptime-Timestamp'));
        self::assertNull($this->poster->header(0, 'X-Uphptime-Signature'), 'no signing secret, no signature');
    }

    public function testRetryAfterIsPassedOn(): void
    {
        $this->poster->answer(new HttpPostResult(429, 120));

        try {
            $this->channel()->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame(120, $deliveryFailedException->retryAfterSeconds);
        }
    }

    public function testSignsTheTimestampAndRawBodyWithTheSecret(): void
    {
        $this->writeSecrets(['hook_signing' => 'shared-secret']);

        $this->channel(signingSecret: 'hook_signing')->send($this->event(), 10);

        $timestamp = $this->poster->header(0, 'X-Uphptime-Timestamp');
        $expected  = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $this->poster->requests[0]['body'], 'shared-secret');
        self::assertSame($expected, $this->poster->header(0, 'X-Uphptime-Signature'));
    }

    public function testSlackFormatSendsAMessageBody(): void
    {
        $this->channel(format: 'slack')->send($this->event(), 5);

        $request = $this->poster->requests[0];
        $body    = json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['text'], array_keys($body));
        self::assertStringContainsString('DOWN: Shop', $body['text']);
    }

    public function testTeamsFormatSendsAnAdaptiveCard(): void
    {
        $this->channel(format: 'teams')->send($this->event(), 5);

        $body = json_decode($this->poster->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('message', $body['type']);
        self::assertSame('AdaptiveCard', $body['attachments'][0]['content']['type']);
    }

    public function testTheChannelsOwnTimeoutCanOnlyShortenTheOneItIsGiven(): void
    {
        $this->channel(timeoutCap: 3)->send($this->event(), 10);
        $this->channel(timeoutCap: 30)->send($this->event(), 10);
        $this->channel()->send($this->event(), 7);

        self::assertSame([3.0, 10.0, 7.0], array_column($this->poster->requests, 'timeout'));
    }

    public function testTheUrlCanComeFromASecretAndNeverAppearsInAnError(): void
    {
        $url = 'https://prod.example.com/workflows/abc/triggers/manual?sig=TOP-SECRET-TOKEN';
        $this->writeSecrets(['flow_url' => $url]);

        $this->channel(url: null, urlSecret: 'flow_url')->send($this->event(), 10);

        self::assertSame($url, $this->poster->requests[0]['url']);

        $this->poster->answer(new RuntimeException('The webhook request failed: Operation timed out.'));
        $this->poster->answer(new HttpPostResult(401));
        foreach ([0, 1] as $attempt) {
            try {
                $this->channel(url: null, urlSecret: 'flow_url')->send($this->event(), 10);
                self::fail('Expected the delivery to fail.');
            } catch (DeliveryFailedException $deliveryFailedException) {
                self::assertStringNotContainsString('TOP-SECRET-TOKEN', $deliveryFailedException->getMessage(), 'attempt ' . $attempt);
            }
        }
    }

    /** @dataProvider retryableStatuses */
    public function testTimeoutRateLimitAndServerErrorsAreRetried(int $status): void
    {
        $this->poster->answer(new HttpPostResult($status));

        try {
            $this->channel()->send($this->event(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
            self::assertSame(sprintf('The webhook answered HTTP %d.', $status), $deliveryFailedException->getMessage());
        }
    }

    protected function setUp(): void
    {
        $this->clock     = new FakeClock('2026-01-01T00:00:00+00:00');
        $this->poster    = new FakeHttpPoster();
        $this->directory = sys_get_temp_dir() . '/uphptime-webhook-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function channel(?string $url = 'https://hooks.example.com/uphptime', ?string $urlSecret = null, ?string $signingSecret = null, bool $allowHttp = false, ?int $timeoutCap = null, string $format = 'json'): WebhookChannel
    {
        $secrets = new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);

        return new WebhookChannel($url, $urlSecret, $signingSecret, $allowHttp, $timeoutCap, $secrets, $this->poster, $this->clock, $format);
    }

    private function event(): NotificationEvent
    {
        return new NotificationEvent(42, EventKind::Down, 'site-a', 'Shop', ['prod'], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self');
    }

    /** @param array<string, string> $values */
    private function writeSecrets(array $values): void
    {
        file_put_contents($this->directory . '/secrets.json', json_encode($values, JSON_THROW_ON_ERROR));
        chmod($this->directory . '/secrets.json', 0600);
    }
}
