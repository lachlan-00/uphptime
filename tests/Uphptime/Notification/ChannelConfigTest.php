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

namespace Uphptime\Tests\Notification;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\ChannelConfig;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;

final class ChannelConfigTest extends TestCase
{
    /** @return array<string, array{string, array<string, mixed>}> */
    public static function invalidEntries(): array
    {
        return [
            'upper case name' => ['Hook', ['type' => 'fake']],
            'name starting with a digit' => ['1hook', ['type' => 'fake']],
            'name too long' => [str_repeat('a', 33), ['type' => 'fake']],
            'missing type' => ['hook', []],
            'empty type' => ['hook', ['type' => '']],
            'non-boolean enabled' => ['hook', ['type' => 'fake', 'enabled' => 'yes']],
            'groups not a list' => ['hook', ['type' => 'fake', 'groups' => 'prod']],
            'groups with a non-string' => ['hook', ['type' => 'fake', 'groups' => [1]]],
            'unknown event kind' => ['hook', ['type' => 'fake', 'events' => ['sideways']]],
        ];
    }

    public function testDefaultsToEnabledForEveryGroupAndKind(): void
    {
        $config = ChannelConfig::fromArray('hook', ['type' => 'fake']);

        self::assertTrue($config->enabled);
        self::assertSame([], $config->groups);
        self::assertSame([], $config->eventKinds);
        self::assertTrue($config->allowsEvent($this->event(EventKind::Recovered, [])));
    }

    public function testFiltersByKindAndGroupLikeAPuller(): void
    {
        $config = ChannelConfig::fromArray('hook', ['type' => 'fake', 'groups' => ['prod', 'web'], 'events' => ['down']]);

        self::assertTrue($config->allowsEvent($this->event(EventKind::Down, ['web'])));
        self::assertFalse($config->allowsEvent($this->event(EventKind::Recovered, ['web'])), 'wrong kind');
        self::assertFalse($config->allowsEvent($this->event(EventKind::Down, ['staging'])), 'wrong group');
        self::assertFalse($config->allowsEvent($this->event(EventKind::Down, [])), 'a group filter needs a matching group');
    }

    public function testParsesTheSharedFieldsAndLeavesTheRestAsSettings(): void
    {
        $config = ChannelConfig::fromArray('team-chat', ['type' => 'fake', 'enabled' => false, 'groups' => ['prod'], 'events' => ['down'], 'url' => 'https://example.test', 'secret' => 'hook_secret']);

        self::assertSame('team-chat', $config->name);
        self::assertSame('fake', $config->type);
        self::assertFalse($config->enabled);
        self::assertSame(['prod'], $config->groups);
        self::assertSame([EventKind::Down], $config->eventKinds);
        self::assertSame(['url' => 'https://example.test', 'secret' => 'hook_secret'], $config->settings);
    }

    /**
     * @param array<string, mixed> $entry
     * @dataProvider invalidEntries
     */
    public function testRejectsAnInvalidEntry(string $name, array $entry): void
    {
        $this->expectException(InvalidArgumentException::class);

        ChannelConfig::fromArray($name, $entry);
    }

    /** @param string[] $groups */
    private function event(EventKind $kind, array $groups): NotificationEvent
    {
        return new NotificationEvent(1, $kind, 'site-a', 'Site A', $groups, new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, null, 'self');
    }
}
