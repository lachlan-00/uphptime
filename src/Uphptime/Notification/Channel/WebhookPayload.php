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

namespace Uphptime\Notification\Channel;

use DateTimeInterface;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;

/**
 * Builds the request body for a webhook "format": the raw event JSON, a Slack incoming-webhook message, or a Teams
 * Workflows ("when a Teams webhook request is received") message carrying an Adaptive Card. The retired Office 365
 * connector card format is deliberately not produced.
 */
final class WebhookPayload
{
    public const FORMATS = ['json', 'slack', 'teams'];

    private const MAX_ERROR_LENGTH = 300;

    /** @return array<string, mixed> */
    public static function build(string $format, NotificationEvent $event): array
    {
        return match ($format) {
            'slack' => ['text' => self::slackText($event)],
            'teams' => self::teams($event),
            default => $event->toArray(),
        };
    }

    // One line, bounded, so a hostile or huge check error cannot flood a channel.
    private static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));

        return mb_strlen($text) > self::MAX_ERROR_LENGTH ? mb_substr($text, 0, self::MAX_ERROR_LENGTH - 1) . '…' : $text;
    }

    /** @return string[] plain detail lines, no markup */
    private static function details(NotificationEvent $event): array
    {
        $lines = [];
        if ($event->kind === EventKind::Down) {
            $lines[] = 'Down since ' . ($event->downSince ?? $event->occurredAt)->format('Y-m-d H:i:s T');
            if ($event->error !== null && $event->error !== '') {
                $lines[] = 'Reason: ' . self::clean($event->error);
            }
        } else {
            $lines[] = 'Recovered at ' . $event->occurredAt->format('Y-m-d H:i:s T');
            if ($event->durationSeconds !== null) {
                $lines[] = 'Down for ' . self::duration($event->durationSeconds);
            }
        }

        $lines[] = 'Reported by ' . $event->source . ' at ' . $event->occurredAt->format(DateTimeInterface::ATOM);

        return $lines;
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }

        $parts = [];
        foreach (['d' => 86400, 'h' => 3600, 'm' => 60] as $unit => $size) {
            if ($seconds >= $size) {
                $parts[] = intdiv($seconds, $size) . $unit;
                $seconds %= $size;
            }
        }

        return implode(' ', array_slice($parts, 0, 2));
    }

    // Slack treats & < > as control characters in message text.
    private static function slackEscape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    private static function slackText(NotificationEvent $event): string
    {
        $icon = $event->kind === EventKind::Down ? ':red_circle: ' : ':large_green_circle: ';
        $text = $icon . '*' . self::slackEscape(self::title($event)) . '*';
        foreach (self::details($event) as $line) {
            $text .= "\n" . self::slackEscape($line);
        }

        return $text;
    }

    /** @return array<string, mixed> */
    private static function teams(NotificationEvent $event): array
    {
        $body = [[
            'type' => 'TextBlock',
            'text' => self::title($event),
            'weight' => 'Bolder',
            'size' => 'Medium',
            'color' => $event->kind === EventKind::Down ? 'Attention' : 'Good',
            'wrap' => true,
        ]];
        foreach (self::details($event) as $line) {
            // Adaptive Card text renders a subset of markdown; escape its markers rather than trust the content.
            $body[] = ['type' => 'TextBlock', 'text' => addcslashes($line, '\\`*_{}[]()#+-.!|<>~'), 'wrap' => true, 'spacing' => 'Small'];
        }

        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => $body,
                ],
            ]],
        ];
    }

    private static function title(NotificationEvent $event): string
    {
        $groups = $event->groups === [] ? '' : ' (' . implode(', ', $event->groups) . ')';

        return ($event->kind === EventKind::Down ? 'DOWN: ' : 'RECOVERED: ') . $event->siteName . $groups;
    }
}
