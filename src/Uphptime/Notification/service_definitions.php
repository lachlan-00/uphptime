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

namespace Uphptime\Notification;

use function DI\autowire;
use function DI\factory;
use function DI\get;

use Psr\Container\ContainerInterface;
use Uphptime\Config\Config;
use Uphptime\Notification\Channel\CommandChannelFactory;
use Uphptime\Notification\Channel\GraphMailChannelFactory;
use Uphptime\Notification\Channel\SmtpChannelFactory;
use Uphptime\Notification\Channel\WebhookChannelFactory;
use Uphptime\Notification\Http\HttpPosterInterface;
use Uphptime\Notification\Http\SafeHttpPoster;
use Uphptime\Notification\Smtp\SafeSmtpStreamFactory;
use Uphptime\Notification\Smtp\SmtpStreamFactoryInterface;
use Uphptime\Pinger\BlockedRanges;
use Uphptime\Pinger\DefaultEgressPolicy;
use Uphptime\Pinger\DnsResolverInterface;
use Uphptime\Pinger\PreferredIpSelector;
use Uphptime\Scheduling\Lockfile;
use Uphptime\Storage\DeliveryRepositoryInterface;
use Uphptime\Storage\EventRepositoryInterface;
use Uphptime\Support\ClockInterface;

return [
    // ChannelFactoryInterface instances, one per channel type; each channel type adds its own.
    'notify.channel_factories' => [get(CommandChannelFactory::class), get(WebhookChannelFactory::class), get(GraphMailChannelFactory::class), get(SmtpChannelFactory::class)],
    CommandChannelFactory::class => autowire(),
    // The same rules as a check: private ranges are blocked unless egress_allowed_ranges allows them.
    'notify.egress_policy' => factory(static fn(ContainerInterface $c): DefaultEgressPolicy => new DefaultEgressPolicy(BlockedRanges::defaults(), $c->get(Config::class)->egressAllowedRanges, [], [])),
    SmtpStreamFactoryInterface::class => factory(static fn(ContainerInterface $c): SmtpStreamFactoryInterface => new SafeSmtpStreamFactory(
        $c->get(DnsResolverInterface::class),
        $c->get('notify.egress_policy'),
        $c->get(PreferredIpSelector::class),
    )),
    SmtpChannelFactory::class => autowire(),
    HttpPosterInterface::class => factory(static fn(ContainerInterface $c): HttpPosterInterface => new SafeHttpPoster(
        $c->get(DnsResolverInterface::class),
        $c->get('notify.egress_policy'),
        $c->get(PreferredIpSelector::class),
        $c->get(Config::class)->httpUserAgent,
    )),
    WebhookChannelFactory::class => autowire(),
    GraphMailChannelFactory::class => autowire(),
    ChannelRegistry::class => factory(static fn(ContainerInterface $c): ChannelRegistry => new ChannelRegistry(
        $c->get(Config::class)->notifyChannels,
        $c->get('notify.channel_factories'),
    )),
    NotificationDispatcher::class => factory(static fn(ContainerInterface $c): NotificationDispatcher => new NotificationDispatcher(
        $c->get(EventRepositoryInterface::class),
        $c->get(DeliveryRepositoryInterface::class),
        $c->get(ChannelRegistry::class),
        $c->get(ClockInterface::class),
        $c->get(Config::class)->notifyRequestTimeoutSeconds,
        [60, 300, 900, 3600],
        max(0, min(3600, $c->get(Config::class)->notifyFlapWindowSeconds)),
    )),
    NotificationRunner::class => factory(static fn(ContainerInterface $c): NotificationRunner => new NotificationRunner(
        $c->get(NotificationDispatcher::class),
        new Lockfile($c->get('data.dir') . '/notify.lock'),
        $c->get(Config::class)->notifyRunBudgetSeconds,
    )),
];
