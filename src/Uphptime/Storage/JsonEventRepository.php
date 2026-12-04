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
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Support\AtomicWriter;

// events.json as one atomically rewritten file; last_id is kept beside the list so ids survive pruning.
final class JsonEventRepository implements EventRepositoryInterface
{
    public function __construct(
        private readonly AtomicWriter $writer,
        private readonly string $path,
    ) {}

    public function after(int $afterId, int $limit): array
    {
        $events = [];

        foreach ($this->rows($this->decodeFile($this->writer->read($this->path))) as $row) {
            if ($row['id'] > $afterId) {
                $events[] = $this->fromArray($row);
            }
        }

        usort($events, static fn(NotificationEvent $a, NotificationEvent $b): int => $a->id <=> $b->id);

        return array_slice($events, 0, max(0, $limit));
    }

    public function append(NotificationEvent $event): NotificationEvent
    {
        $stored = $event;

        $this->writer->readModifyWrite($this->path, function (?string $current) use ($event, &$stored): string {
            $data   = $this->decodeFile($current);
            $rows   = $this->rows($data);
            $nextId = $this->lastId($data, $rows) + 1;
            $stored = $event->withId($nextId);
            $rows[] = $this->toArray($stored);

            return $this->encodeFile($nextId, $rows);
        });

        return $stored;
    }

    public function lastForSite(string $siteId): ?NotificationEvent
    {
        $last = null;

        foreach ($this->rows($this->decodeFile($this->writer->read($this->path))) as $row) {
            if ($row['site_id'] === $siteId && ($last === null || $row['id'] > $last['id'])) {
                $last = $row;
            }
        }

        return $last === null ? null : $this->fromArray($last);
    }

    public function latestId(): int
    {
        $data = $this->decodeFile($this->writer->read($this->path));

        return $this->lastId($data, $this->rows($data));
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
                static fn(array $row): bool => new DateTimeImmutable($row['occurred_at']) >= $cutoff,
            ));

            $removed = count($rows) - count($kept);

            return $removed === 0 ? null : $this->encodeFile($this->lastId($data, $rows), $kept);
        });

        return $removed;
    }

    /** @return array<string, mixed> */
    private function decodeFile(?string $contents): array
    {
        $decoded = $contents === null ? null : json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function encodeFile(int $lastId, array $rows): string
    {
        return json_encode(['schema_version' => 1, 'last_id' => $lastId, 'events' => $rows], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @param array<string, mixed> $row */
    private function fromArray(array $row): NotificationEvent
    {
        return new NotificationEvent(
            id: (int) $row['id'],
            kind: EventKind::from((string) $row['kind']),
            siteId: (string) $row['site_id'],
            siteName: (string) $row['site_name'],
            groups: array_values(array_map(strval(...), is_array($row['groups'] ?? null) ? $row['groups'] : [])),
            occurredAt: new DateTimeImmutable((string) $row['occurred_at']),
            downSince: isset($row['down_since']) ? new DateTimeImmutable((string) $row['down_since']) : null,
            durationSeconds: isset($row['duration_seconds']) ? (int) $row['duration_seconds'] : null,
            error: isset($row['error']) ? (string) $row['error'] : null,
            source: (string) $row['source'],
        );
    }

    // The highest id ever assigned: the recorded counter, or the largest stored id if the file predates it.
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
        $rows = $data['events'] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /** @return array<string, mixed> */
    private function toArray(NotificationEvent $event): array
    {
        return [
            'id' => $event->id,
            'kind' => $event->kind->value,
            'site_id' => $event->siteId,
            'site_name' => $event->siteName,
            'groups' => $event->groups,
            'occurred_at' => $event->occurredAt->format(DateTimeInterface::ATOM),
            'down_since' => $event->downSince?->format(DateTimeInterface::ATOM),
            'duration_seconds' => $event->durationSeconds,
            'error' => $event->error,
            'source' => $event->source,
        ];
    }
}
