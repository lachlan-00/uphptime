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

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\ChannelRegistry;

final class ChannelRegistryTest extends TestCase
{
    public function testABrokenEntryIsRecordedAndNeverStopsTheOthers(): void
    {
        $registry = new ChannelRegistry([
            'good' => ['type' => 'fake'],
            'Bad Name' => ['type' => 'fake'],
            'no-type' => [],
            'mystery' => ['type' => 'carrier-pigeon'],
            'not-an-object' => 'text',
        ], [new FakeChannelFactory()]);

        self::assertSame(['good'], array_keys($registry->configs()));
        self::assertSame(['Bad Name', 'no-type', 'mystery', 'not-an-object'], array_keys($registry->errors()));
        self::assertStringContainsString('carrier-pigeon', $registry->errors()['mystery']);
        self::assertTrue($registry->isKnown('mystery'));
        self::assertTrue($registry->isKnown('good'));
        self::assertFalse($registry->isKnown('ghost'));
    }

    public function testAFactoryRejectingItsSettingsSurfacesWhenTheChannelIsBuilt(): void
    {
        $registry = new ChannelRegistry(['hook' => ['type' => 'fake', 'broken' => true]], [new FakeChannelFactory()]);

        self::assertSame(['hook'], array_keys($registry->configs()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('missing its secret');

        $registry->channel('hook');
    }

    public function testAskingForABrokenOrUnknownChannelThrowsWithTheReason(): void
    {
        $registry = new ChannelRegistry(['mystery' => ['type' => 'carrier-pigeon']], [new FakeChannelFactory()]);

        try {
            $registry->channel('mystery');
            self::fail('Expected an exception.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('carrier-pigeon', $invalidArgumentException->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);

        $registry->channel('ghost');
    }

    public function testBuildsConfiguredChannelsOnFirstUseAndReusesThem(): void
    {
        $factory  = new FakeChannelFactory();
        $registry = new ChannelRegistry(['hook' => ['type' => 'fake']], [$factory]);

        self::assertSame($factory->channel('hook'), $registry->channel('hook'));
        self::assertSame($registry->channel('hook'), $registry->channel('hook'));
        self::assertSame(['hook'], array_keys($registry->configs()));
        self::assertSame([], $registry->errors());
    }
}
