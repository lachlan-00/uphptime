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

namespace Uphptime\Tests\Cli\Commands;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Cli\Commands\EventsListCommand;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Tests\Cli\FakeConsoleOutput;
use Uphptime\Tests\Storage\InMemoryEventRepository;

final class EventsListCommandTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function invalidInvocations(): array
    {
        return ['text after' => ['--after=abc'], 'zero limit' => ['--limit=0'], 'text limit' => ['--limit=lots']];
    }

    public function testDefaultsToTheStartOfTheFeed(): void
    {
        $output = new FakeConsoleOutput();

        (new EventsListCommand($this->seeded(2), $output))->run([]);

        self::assertSame([1, 2], array_column($output->lastLineDecoded()['events'], 'id'));
    }

    public function testPrintsEventsAfterTheCursorWithTheLatestId(): void
    {
        $events = $this->seeded(3);
        $output = new FakeConsoleOutput();

        $exitCode = (new EventsListCommand($events, $output))->run(['--after=1', '--limit=1']);

        self::assertSame(0, $exitCode);
        $printed = $output->lastLineDecoded();
        self::assertSame(3, $printed['latest_id']);
        self::assertSame([2], array_column($printed['events'], 'id'));
        self::assertSame('down', $printed['events'][0]['kind']);
    }

    /** @dataProvider invalidInvocations */
    public function testRejectsNonNumericOptions(string $argument): void
    {
        self::assertSame(1, (new EventsListCommand($this->seeded(1), new FakeConsoleOutput()))->run([$argument]));
    }

    private function seeded(int $count): InMemoryEventRepository
    {
        $events = new InMemoryEventRepository();
        for ($i = 0; $i < $count; $i++) {
            $events->append(new NotificationEvent(0, EventKind::Down, 'a', 'A', [], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, null, 'self'));
        }

        return $events;
    }
}
