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

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use Uphptime\Storage\DeliveryRepositoryInterface;
use Uphptime\Storage\EventRepositoryInterface;
use Uphptime\Support\ClockInterface;

/**
 * Turns new feed events into deliveries and sends the ones that are due. Nothing in here may stop the caller:
 * a failing channel is recorded on its delivery and retried, never thrown. Per site, events go out in order, so a
 * recovery is only sent once the down before it was sent or gave up.
 */
final class NotificationDispatcher
{
    private const ENQUEUE_BATCH = 200;

    private const MAX_DELIVERIES_PER_RUN = 500;

    private const MAX_ENQUEUE_BATCHES_PER_CHANNEL = 5;

    private const MAX_ERROR_LENGTH = 500;

    private const MAX_FLAP_SCAN_BATCHES = 5;

    private const MAX_RETRY_AFTER_SECONDS = 3600;

    private int $suppressed = 0;

    /**
     * @param int[] $retryDelaysSeconds the wait after each failed attempt; once they run out, the next failure is final
     * @param int $flapWindowSeconds 0 sends every down at once; above 0 a down waits this long after it occurred, and one that recovers inside the window is never sent, nor is its recovery
     */
    public function __construct(
        private readonly EventRepositoryInterface $events,
        private readonly DeliveryRepositoryInterface $deliveries,
        private readonly ChannelRegistry $channels,
        private readonly ClockInterface $clock,
        private readonly int $requestTimeoutSeconds = 10,
        private readonly array $retryDelaysSeconds = [60, 300, 900, 3600],
        private readonly int $flapWindowSeconds = 0,
    ) {}

    // One pass: enqueue what is new, then send what is due until the time budget is spent.
    public function run(int $budgetSeconds): DispatchSummary
    {
        $deadline         = $this->clock->now()->getTimestamp() + max(0, $budgetSeconds);
        $this->suppressed = 0;
        $enqueued         = $this->enqueueNewEvents();

        $sent            = $retrying = $dead = $held = 0;
        $budgetExhausted = false;

        foreach ($this->deliveries->due($this->clock->now(), self::MAX_DELIVERIES_PER_RUN) as $delivery) {
            if ($this->clock->now()->getTimestamp() >= $deadline) {
                $budgetExhausted = true;

                break;
            }

            $outcome = $this->deliver($delivery, $deadline);

            match ($outcome) {
                DeliveryStatus::Sent => ++$sent,
                DeliveryStatus::Failed => ++$retrying,
                DeliveryStatus::Dead => ++$dead,
                DeliveryStatus::Pending => ++$held,
                DeliveryStatus::Suppressed => null, // counted in $this->suppressed, which also covers the recovery suppressed with it
            };
        }

        return new DispatchSummary($enqueued, $sent, $retrying, $dead, $held, $budgetExhausted, $this->channels->errors(), $this->suppressed);
    }

    // Sends a clearly marked test event straight to one channel, without storing or queueing anything.
    public function sendTest(string $channel): void
    {
        $now   = $this->clock->now();
        $event = new NotificationEvent(0, EventKind::Recovered, 'uphptime-test', 'uPHPtime test notification', [], $now, null, null, null, 'notify:test');

        $this->channels->channel($channel)->send($event, $this->requestTimeoutSeconds);
    }

    /**
     * A first attempt at a down waits until the flap window has passed since it occurred. If the site's next event is a
     * recovery inside that window, neither is sent. Returns null to carry on and send, or the outcome to report instead.
     * The recovery is only considered once it has been queued for this channel (it is at or behind the channel's
     * cursor), so a recovery that arrives mid-pass is never left to go out on its own.
     */
    private function applyFlapWindow(Delivery $delivery, NotificationEvent $event): ?DeliveryStatus
    {
        if ($event->kind !== EventKind::Down || $delivery->status !== DeliveryStatus::Pending) {
            // A recovery whose down was suppressed was suppressed with it, possibly after this list was loaded.
            $current = $this->deliveries->find($delivery->eventId, $delivery->channel);

            return $current instanceof Delivery && $current->status === DeliveryStatus::Suppressed ? DeliveryStatus::Suppressed : null;
        }

        $holdUntil = $event->occurredAt->getTimestamp() + $this->flapWindowSeconds;
        $recovery  = $this->recoveryWithin($event, $holdUntil, $this->deliveries->cursor($delivery->channel) ?? 0);

        if ($recovery instanceof NotificationEvent) {
            $reason = sprintf('Suppressed: the site recovered within the %d second flap window.', $this->flapWindowSeconds);
            $this->deliveries->save($delivery->suppressed($reason));
            ++$this->suppressed;

            $recoveryDelivery = $this->deliveries->find($recovery->id, $delivery->channel);
            if ($recoveryDelivery instanceof Delivery && !$recoveryDelivery->status->isFinal()) {
                $this->deliveries->save($recoveryDelivery->suppressed($reason));
                ++$this->suppressed;
            }

            return DeliveryStatus::Suppressed;
        }

        return $this->clock->now()->getTimestamp() < $holdUntil ? DeliveryStatus::Pending : null;
    }

    private function backoff(int $attemptsSoFar, ?int $retryAfterSeconds): ?DateTimeImmutable
    {
        $delay = $this->retryDelaysSeconds[$attemptsSoFar] ?? null;
        if ($delay === null) {
            return null;
        }

        $delay = max($delay, min(max(0, (int) $retryAfterSeconds), self::MAX_RETRY_AFTER_SECONDS));

        return $this->clock->now()->add(new DateInterval(sprintf('PT%dS', $delay)));
    }

    // Returns Pending for a delivery left alone this pass (held back by an earlier event or by a disabled channel).
    private function deliver(Delivery $delivery, int $deadline): DeliveryStatus
    {
        if (!$this->channels->isKnown($delivery->channel)) {
            $this->deliveries->save($delivery->abandoned('Channel is no longer configured.'));

            return DeliveryStatus::Dead;
        }

        $config = $this->channels->config($delivery->channel);
        if (!$config instanceof ChannelConfig || !$config->enabled) {
            return DeliveryStatus::Pending;
        }

        if ($this->deliveries->hasUnfinishedBefore($delivery->channel, $delivery->siteId, $delivery->eventId)) {
            return DeliveryStatus::Pending;
        }

        $event = $this->events->after($delivery->eventId - 1, 1)[0] ?? null;
        if (!$event instanceof NotificationEvent || $event->id !== $delivery->eventId) {
            $this->deliveries->save($delivery->abandoned('The event no longer exists.'));

            return DeliveryStatus::Dead;
        }

        if ($this->flapWindowSeconds > 0) {
            $flap = $this->applyFlapWindow($delivery, $event);
            if ($flap instanceof DeliveryStatus) {
                return $flap;
            }
        }

        $timeout = max(1, min($this->requestTimeoutSeconds, $deadline - $this->clock->now()->getTimestamp()));

        try {
            $this->channels->channel($delivery->channel)->send($event, $timeout);
        } catch (DeliveryFailedException $deliveryFailedException) {
            return $this->recordFailure($delivery, $deliveryFailedException->getMessage(), $deliveryFailedException->retryable, $deliveryFailedException->retryAfterSeconds);
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $this->recordFailure($delivery, $invalidArgumentException->getMessage(), true);
        } catch (Throwable $throwable) {
            return $this->recordFailure($delivery, $throwable::class . ': ' . $throwable->getMessage(), true);
        }

        $this->deliveries->save($delivery->sent($this->clock->now()));

        return DeliveryStatus::Sent;
    }

    // Creates a pending delivery per matching event for each enabled channel; a channel seen for the first time, or switched off meanwhile, skips to the newest event, so enabling it never replays history.
    private function enqueueNewEvents(): int
    {
        $enqueued = 0;

        foreach ($this->channels->configs() as $name => $config) {
            $cursor = $this->deliveries->cursor($name);
            if ($cursor === null || !$config->enabled) {
                $latest = $this->events->latestId();
                if ($cursor !== $latest) {
                    $this->deliveries->setCursor($name, $latest);
                }

                continue;
            }

            for ($batch = 0; $batch < self::MAX_ENQUEUE_BATCHES_PER_CHANNEL; $batch++) {
                $events = $this->events->after($cursor, self::ENQUEUE_BATCH);
                if ($events === []) {
                    break;
                }

                foreach ($events as $event) {
                    if ($config->allowsEvent($event) && $this->deliveries->enqueue(Delivery::pending($event, $name, $this->clock->now())) instanceof Delivery) {
                        $enqueued++;
                    }

                    $cursor = $event->id;
                }

                $this->deliveries->setCursor($name, $cursor);
            }
        }

        return $enqueued;
    }

    private function recordFailure(Delivery $delivery, string $message, bool $retryable, ?int $retryAfterSeconds = null): DeliveryStatus
    {
        $error  = mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message) ?? '', 0, self::MAX_ERROR_LENGTH);
        $failed = $delivery->failed($error, $retryable ? $this->backoff($delivery->attempts, $retryAfterSeconds) : null);
        $this->deliveries->save($failed);

        return $failed->status;
    }

    // The site's next event after the down, if it is a recovery that occurred by $holdUntil and is no newer than $upToId.
    private function recoveryWithin(NotificationEvent $down, int $holdUntil, int $upToId): ?NotificationEvent
    {
        $after = $down->id;
        for ($batch = 0; $batch < self::MAX_FLAP_SCAN_BATCHES; $batch++) {
            $events = $this->events->after($after, self::ENQUEUE_BATCH);
            if ($events === []) {
                return null;
            }

            foreach ($events as $candidate) {
                if ($candidate->id > $upToId || $candidate->occurredAt->getTimestamp() > $holdUntil) {
                    return null;
                }

                if ($candidate->siteId === $down->siteId) {
                    return $candidate->kind === EventKind::Recovered ? $candidate : null;
                }

                $after = $candidate->id;
            }
        }

        return null;
    }
}
