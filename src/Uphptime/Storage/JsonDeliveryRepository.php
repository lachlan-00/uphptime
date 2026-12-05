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

namespace Uphptime\Storage;

use DateTimeImmutable;
use DateTimeInterface;
use Uphptime\Notification\Delivery;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Support\AtomicWriter;

// deliveries.json as one atomically rewritten file holding the deliveries, each channel's cursor and the last id handed out.
final class JsonDeliveryRepository implements DeliveryRepositoryInterface
{
    public function __construct(
        private readonly AtomicWriter $writer,
        private readonly string $path,
    ) {}

    public function cursor(string $channel): ?int
    {
        $cursors = $this->decodeFile($this->writer->read($this->path))['cursors'] ?? [];

        return is_array($cursors) && isset($cursors[$channel]) ? (int) $cursors[$channel] : null;
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        $due = [];

        foreach ($this->rows($this->decodeFile($this->writer->read($this->path))) as $row) {
            $delivery = $this->fromArray($row);
            if (!$delivery->status->isFinal() && $delivery->nextAttemptAt <= $now) {
                $due[] = $delivery;
            }
        }

        usort($due, static fn(Delivery $a, Delivery $b): int => [$a->eventId, $a->id] <=> [$b->eventId, $b->id]);

        return array_slice($due, 0, max(0, $limit));
    }

    public function enqueue(Delivery $delivery): ?Delivery
    {
        $stored = null;

        $this->writer->readModifyWrite($this->path, function (?string $current) use ($delivery, &$stored): ?string {
            $data = $this->decodeFile($current);
            $rows = $this->rows($data);

            foreach ($rows as $row) {
                if ((int) $row['event_id'] === $delivery->eventId && $row['channel'] === $delivery->channel) {
                    return null;
                }
            }

            $nextId = $this->lastId($data, $rows) + 1;
            $stored = $delivery->withId($nextId);
            $rows[] = $this->toArray($stored);

            return $this->encodeFile($nextId, $this->cursors($data), $rows);
        });

        return $stored;
    }

    public function find(int $eventId, string $channel): ?Delivery
    {
        foreach ($this->rows($this->decodeFile($this->writer->read($this->path))) as $row) {
            if ((int) $row['event_id'] === $eventId && $row['channel'] === $channel) {
                return $this->fromArray($row);
            }
        }

        return null;
    }

    public function hasUnfinishedBefore(string $channel, string $siteId, int $eventId): bool
    {
        foreach ($this->rows($this->decodeFile($this->writer->read($this->path))) as $row) {
            if ($row['channel'] === $channel && $row['site_id'] === $siteId && (int) $row['event_id'] < $eventId && !DeliveryStatus::from((string) $row['status'])->isFinal()) {
                return true;
            }
        }

        return false;
    }

    public function pruneBefore(DateTimeImmutable $cutoff): int
    {
        $removed = 0;

        $this->writer->readModifyWrite($this->path, function (?string $current) use ($cutoff, &$removed): ?string {
            if ($current === null) {
                return null;
            }

            $data = $this->decodeFile($current);
            $rows = $this->rows($data);
            $kept = array_values(array_filter(
                $rows,
                static fn(array $row): bool => new DateTimeImmutable((string) $row['created_at']) >= $cutoff,
            ));

            $removed = count($rows) - count($kept);

            return $removed === 0 ? null : $this->encodeFile($this->lastId($data, $rows), $this->cursors($data), $kept);
        });

        return $removed;
    }

    public function recent(array $statuses, int $limit): array
    {
        $found = [];

        foreach ($this->rows($this->decodeFile($this->writer->read($this->path))) as $row) {
            $delivery = $this->fromArray($row);
            if ($statuses === [] || in_array($delivery->status, $statuses, true)) {
                $found[] = $delivery;
            }
        }

        usort($found, static fn(Delivery $a, Delivery $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, max(0, $limit));
    }

    public function save(Delivery $delivery): void
    {
        $this->writer->readModifyWrite($this->path, function (?string $current) use ($delivery): ?string {
            $data    = $this->decodeFile($current);
            $rows    = $this->rows($data);
            $changed = false;

            foreach ($rows as $index => $row) {
                if ((int) $row['id'] === $delivery->id) {
                    $rows[$index] = $this->toArray($delivery);
                    $changed      = true;
                }
            }

            return $changed ? $this->encodeFile($this->lastId($data, $rows), $this->cursors($data), $rows) : null;
        });
    }

    public function setCursor(string $channel, int $eventId): void
    {
        $this->writer->readModifyWrite($this->path, function (?string $current) use ($channel, $eventId): string {
            $data    = $this->decodeFile($current);
            $rows    = $this->rows($data);
            $cursors = $this->cursors($data);

            $cursors[$channel] = $eventId;

            return $this->encodeFile($this->lastId($data, $rows), $cursors, $rows);
        });
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, int>
     */
    private function cursors(array $data): array
    {
        $cursors = [];

        foreach (is_array($data['cursors'] ?? null) ? $data['cursors'] : [] as $channel => $eventId) {
            $cursors[(string) $channel] = (int) $eventId;
        }

        return $cursors;
    }

    /** @return array<string, mixed> */
    private function decodeFile(?string $contents): array
    {
        $decoded = $contents === null ? null : json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, int> $cursors
     * @param array<int, array<string, mixed>> $rows
     */
    private function encodeFile(int $lastId, array $cursors, array $rows): string
    {
        return json_encode(
            ['schema_version' => 1, 'last_id' => $lastId, 'cursors' => (object) $cursors, 'deliveries' => $rows],
            JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /** @param array<string, mixed> $row */
    private function fromArray(array $row): Delivery
    {
        return new Delivery(
            id: (int) $row['id'],
            eventId: (int) $row['event_id'],
            channel: (string) $row['channel'],
            siteId: (string) $row['site_id'],
            status: DeliveryStatus::from((string) $row['status']),
            attempts: (int) $row['attempts'],
            nextAttemptAt: new DateTimeImmutable((string) $row['next_attempt_at']),
            lastError: isset($row['last_error']) ? (string) $row['last_error'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            sentAt: isset($row['sent_at']) ? new DateTimeImmutable((string) $row['sent_at']) : null,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $rows
     */
    private function lastId(array $data, array $rows): int
    {
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);

        return max((int) ($data['last_id'] ?? 0), $ids === [] ? 0 : max($ids));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $data): array
    {
        $rows = $data['deliveries'] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /** @return array<string, mixed> */
    private function toArray(Delivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'event_id' => $delivery->eventId,
            'channel' => $delivery->channel,
            'site_id' => $delivery->siteId,
            'status' => $delivery->status->value,
            'attempts' => $delivery->attempts,
            'next_attempt_at' => $delivery->nextAttemptAt->format(DateTimeInterface::ATOM),
            'last_error' => $delivery->lastError,
            'created_at' => $delivery->createdAt->format(DateTimeInterface::ATOM),
            'sent_at' => $delivery->sentAt?->format(DateTimeInterface::ATOM),
        ];
    }
}
