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
use Uphptime\Notification\Channel\WebhookPayload;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;

final class WebhookPayloadTest extends TestCase
{
    public function testJsonFormatIsTheEventShape(): void
    {
        $event = $this->down('http_503');

        self::assertSame($event->toArray(), WebhookPayload::build('json', $event));
    }

    public function testLongErrorsAreTruncated(): void
    {
        $payload = WebhookPayload::build('slack', $this->down(str_repeat('x', 5000)));

        self::assertLessThan(700, strlen($payload['text']));
        self::assertStringContainsString('…', $payload['text']);
    }

    public function testRecoveredShowsTheOutageLength(): void
    {
        $event   = new NotificationEvent(43, EventKind::Recovered, 'a', 'Shop', [], new DateTimeImmutable('2026-01-01T01:00:00+00:00'), new DateTimeImmutable('2026-01-01T00:00:00+00:00'), 3725, null, 'self');
        $payload = WebhookPayload::build('slack', $event);

        self::assertStringContainsString(':large_green_circle: *RECOVERED: Shop*', $payload['text']);
        self::assertStringContainsString('Down for 1h 2m', $payload['text']);
    }

    public function testSlackEscapesControlCharactersAndFlattensErrors(): void
    {
        $payload = WebhookPayload::build('slack', $this->down("<!channel> & <http://evil|x>\nsecond line"));

        self::assertStringNotContainsString('<!channel>', $payload['text']);
        self::assertStringContainsString('&lt;!channel&gt; &amp; &lt;http://evil|x&gt; second line', $payload['text']);
    }

    public function testSlackIsASingleTextField(): void
    {
        $payload = WebhookPayload::build('slack', $this->down('http_503'));

        self::assertSame(['text'], array_keys($payload));
        self::assertStringContainsString(':red_circle: *DOWN: Shop (prod, web)*', $payload['text']);
        self::assertStringContainsString('Reason: http_503', $payload['text']);
    }

    public function testTeamsEscapesMarkdownInTheReason(): void
    {
        $payload = WebhookPayload::build('teams', $this->down('[click](http://evil) **bold**'));
        $texts   = array_column($payload['attachments'][0]['content']['body'], 'text');

        self::assertStringContainsString('\[click\]\(http://evil\) \*\*bold\*\*', implode("\n", $texts));
    }

    public function testTeamsIsAnAdaptiveCardMessage(): void
    {
        $payload = WebhookPayload::build('teams', $this->down('http_503'));

        self::assertSame('message', $payload['type']);
        self::assertCount(1, $payload['attachments']);
        self::assertSame('application/vnd.microsoft.card.adaptive', $payload['attachments'][0]['contentType']);

        $card = $payload['attachments'][0]['content'];
        self::assertSame('AdaptiveCard', $card['type']);
        self::assertSame('DOWN: Shop (prod, web)', $card['body'][0]['text']);
        self::assertSame('Attention', $card['body'][0]['color']);
        self::assertArrayNotHasKey('themeColor', $payload, 'the retired MessageCard format must not be produced');
        self::assertNotSame('MessageCard', $payload['type']);
    }

    private function down(string $error): NotificationEvent
    {
        return new NotificationEvent(42, EventKind::Down, 'site-a', 'Shop', ['prod', 'web'], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, $error, 'self');
    }
}
