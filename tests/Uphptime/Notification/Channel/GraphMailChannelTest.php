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
use Uphptime\Notification\Channel\GraphMailChannel;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\Http\HttpPostResult;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Pinger\EgressPolicyException;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Notification\Http\FakeHttpPoster;
use Uphptime\Tests\Support\FakeClock;

final class GraphMailChannelTest extends TestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private FakeClock $clock;
    private string $directory;
    private FakeHttpPoster $poster;

    public function testABadRequestIsFinal(): void
    {
        $this->token();
        $this->poster->answer(new HttpPostResult(400, null, '{"error":{"code":"ErrorInvalidRecipients"}}'));

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertFalse($deliveryFailedException->retryable);
        }
    }

    public function testAccessDeniedIsRetryableBecauseAnOperatorCanFixThePolicy(): void
    {
        $this->token();
        $this->poster->answer(new HttpPostResult(403, null, '{"error":{"code":"ErrorAccessDenied"}}'));

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('(ErrorAccessDenied)', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }
    }

    public function testAMissingClientSecretIsReportedWithoutAnyRequest(): void
    {
        $this->writeSecrets([]);

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('Secret "graph_secret" is not set.', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertSame([], $this->poster->requests);
    }

    public function testAnExpiredTokenIsDroppedSoTheNextSendSignsInAgain(): void
    {
        $this->token();
        $this->poster->answer(new HttpPostResult(401, null, '{"error":{"code":"InvalidAuthenticationToken"}}'));
        $channel = $this->channel();

        try {
            $channel->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertTrue($deliveryFailedException->retryable);
        }

        $this->token();
        $channel->send($this->event(), 5);
        self::assertCount(4, $this->poster->requests, 'sign in, rejected send, sign in again, send');
    }

    public function testARejectedSignInIsRetryableAndNamesOnlyTheErrorCode(): void
    {
        $this->poster->answer(new HttpPostResult(401, null, '{"error":"invalid_client","error_description":"AADSTS7000215: Invalid client secret TOP-SECRET-VALUE"}'));

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('Microsoft sign-in answered HTTP 401 (invalid_client).', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertCount(1, $this->poster->requests, 'no mail attempt without a token');
    }

    public function testATokenResponseWithoutAnAccessTokenFails(): void
    {
        $this->poster->answer(new HttpPostResult(200, null, '{"expires_in":3600}'));

        $this->expectException(DeliveryFailedException::class);
        $this->channel()->send($this->event(), 5);
    }

    public function testNothingSecretAppearsInAnyFailureMessage(): void
    {
        $this->poster->answer(new HttpPostResult(400, null, '{"error":"invalid_request","error_description":"TOP-SECRET-VALUE ACCESS-TOKEN"}'));

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringNotContainsString('TOP-SECRET-VALUE', $deliveryFailedException->getMessage());
            self::assertStringNotContainsString('ACCESS-TOKEN', $deliveryFailedException->getMessage());
        }
    }

    public function testSaveToSentItemsIsPassedThrough(): void
    {
        $this->token();
        $this->channel(save: true)->send($this->event(), 5);

        $body = json_decode($this->poster->requests[1]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($body['saveToSentItems']);
    }

    public function testServerErrorsAreRetryable(): void
    {
        $this->token();
        $this->poster->answer(new HttpPostResult(503));

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('Microsoft Graph sendMail answered HTTP 503.', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }
    }

    public function testSignsInThenSendsTheMail(): void
    {
        $this->token();
        $this->poster->answer(new HttpPostResult(202));

        $this->channel()->send($this->event(), 5);

        self::assertCount(2, $this->poster->requests);

        $token = $this->poster->requests[0];
        self::assertSame('https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/token', $token['url']);
        parse_str($token['body'], $form);
        self::assertSame('client_credentials', $form['grant_type']);
        self::assertSame('cid-1111-guid', $form['client_id']);
        self::assertSame('TOP-SECRET-VALUE', $form['client_secret']);
        self::assertSame('https://graph.microsoft.com/.default', $form['scope']);

        $send = $this->poster->requests[1];
        self::assertSame('https://graph.microsoft.com/v1.0/users/alerts@example.com/sendMail', $send['url']);
        self::assertSame('Bearer ACCESS-TOKEN', $this->poster->header(1, 'Authorization'));

        $body = json_decode($send['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('[uPHPtime] DOWN: Shop (prod)', $body['message']['subject']);
        self::assertSame('Text', $body['message']['body']['contentType']);
        self::assertStringContainsString('Reason: http_503', $body['message']['body']['content']);
        self::assertSame([['emailAddress' => ['address' => 'ops@example.com']], ['emailAddress' => ['address' => 'oncall@example.com']]], $body['message']['toRecipients']);
        self::assertFalse($body['saveToSentItems']);
    }

    public function testTheTimeoutCapOnlyShortens(): void
    {
        $this->token();
        $this->channel(timeoutCap: 3)->send($this->event(), 10);

        self::assertSame(3.0, $this->poster->requests[0]['timeout']);
        self::assertSame(3.0, $this->poster->requests[1]['timeout']);
    }

    public function testTheTokenIsReusedUntilItNearlyExpires(): void
    {
        $this->token(3600);
        $channel = $this->channel();

        $channel->send($this->event(), 5);
        $this->clock->advance('+3000 seconds');
        $channel->send($this->event(), 5);
        self::assertCount(3, $this->poster->requests, 'one token request, two sends');

        $this->token(3600);
        $this->clock->advance('+600 seconds');
        $channel->send($this->event(), 5);
        self::assertCount(5, $this->poster->requests, 'a fresh token once within a minute of expiry');
    }

    public function testThrottlingIsRetryableAndHonoursRetryAfter(): void
    {
        $this->token();
        $this->poster->answer(new HttpPostResult(429, 120, '{"error":{"code":"ApplicationThrottled","message":"Slow down"}}'));

        try {
            $this->channel()->send($this->event(), 5);
            self::fail('Expected a failure.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('Microsoft Graph sendMail answered HTTP 429 (ApplicationThrottled).', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
            self::assertSame(120, $deliveryFailedException->retryAfterSeconds);
        }
    }

    public function testTransportAndEgressFailuresAreRetryable(): void
    {
        foreach ([new RuntimeException('The webhook request failed: Timeout was reached.'), new EgressPolicyException('blocked')] as $failure) {
            $this->poster->answer($failure);

            try {
                $this->channel()->send($this->event(), 5);
                self::fail('Expected a failure.');
            } catch (DeliveryFailedException $deliveryFailedException) {
                self::assertTrue($deliveryFailedException->retryable);
            }
        }
    }

    protected function setUp(): void
    {
        $this->clock     = new FakeClock('2026-01-01T00:00:00+00:00');
        $this->poster    = new FakeHttpPoster();
        $this->directory = sys_get_temp_dir() . '/uphptime-graph-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->writeSecrets(['graph_secret' => 'TOP-SECRET-VALUE']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function channel(?int $timeoutCap = null, bool $save = false): GraphMailChannel
    {
        $secrets = new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);

        return new GraphMailChannel(self::TENANT, 'cid-1111-guid', 'graph_secret', 'alerts@example.com', ['ops@example.com', 'oncall@example.com'], $save, $timeoutCap, $secrets, $this->poster, $this->clock);
    }

    private function event(): NotificationEvent
    {
        return new NotificationEvent(42, EventKind::Down, 'site-a', 'Shop', ['prod'], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self');
    }

    private function token(int $expiresIn = 3599): void
    {
        $this->poster->answer(new HttpPostResult(200, null, json_encode(['token_type' => 'Bearer', 'expires_in' => $expiresIn, 'access_token' => 'ACCESS-TOKEN'], JSON_THROW_ON_ERROR)));
    }

    /** @param array<string, string> $values */
    private function writeSecrets(array $values): void
    {
        file_put_contents($this->directory . '/secrets.json', json_encode($values, JSON_THROW_ON_ERROR));
        chmod($this->directory . '/secrets.json', 0600);
    }
}
