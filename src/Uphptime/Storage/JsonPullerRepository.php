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
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Support\AtomicWriter;

// pullers.json as a single atomically rewritten file, the same pattern as JsonPeerRepository.
final class JsonPullerRepository implements PullerRepositoryInterface
{
    public function __construct(
        private readonly AtomicWriter $writer,
        private readonly string $path,
    ) {}

    public function all(): array
    {
        return array_map($this->pullerFromArray(...), $this->rows($this->decodeFile($this->writer->read($this->path))));
    }

    public function find(string $id): ?Puller
    {
        foreach ($this->all() as $puller) {
            if ($puller->id === $id) {
                return $puller;
            }
        }

        return null;
    }

    public function findByKeyId(string $keyId): ?array
    {
        foreach ($this->all() as $puller) {
            $key = $puller->findKey($keyId);
            if ($key instanceof PullerKey) {
                return ['puller' => $puller, 'key' => $key];
            }
        }

        return null;
    }

    public function recordSeen(string $pullerId, string $keyId, DateTimeImmutable $at, int $cursor): void
    {
        $this->writer->readModifyWrite($this->path, function (?string $current) use ($pullerId, $keyId, $at, $cursor): ?string {
            $rows    = $this->rows($this->decodeFile($current));
            $touched = false;

            foreach ($rows as $index => $row) {
                if ($row['id'] !== $pullerId) {
                    continue;
                }

                $rows[$index]['last_seen_at'] = $at->format(DateTimeInterface::ATOM);
                $rows[$index]['last_cursor']  = $cursor;
                $rows[$index]['last_key_id']  = $keyId;

                foreach ($row['keys'] ?? [] as $keyIndex => $key) {
                    if (($key['key_id'] ?? null) === $keyId) {
                        $rows[$index]['keys'][$keyIndex]['last_used_at'] = $at->format(DateTimeInterface::ATOM);
                    }
                }

                $touched = true;
            }

            return $touched ? $this->encodeFile($rows) : null;
        });
    }

    public function remove(string $id): void
    {
        $this->writer->readModifyWrite($this->path, function (?string $current) use ($id): string {
            $rows = array_values(array_filter(
                $this->rows($this->decodeFile($current)),
                static fn(array $row): bool => $row['id'] !== $id,
            ));

            return $this->encodeFile($rows);
        });
    }

    public function save(Puller $puller): void
    {
        $this->writer->readModifyWrite($this->path, function (?string $current) use ($puller): string {
            $rows  = $this->rows($this->decodeFile($current));
            $found = false;

            foreach ($rows as $index => $existing) {
                if ($existing['id'] === $puller->id) {
                    $rows[$index] = $this->pullerToArray($puller, $existing);
                    $found        = true;
                    break;
                }
            }

            if (!$found) {
                $rows[] = $this->pullerToArray($puller, null);
            }

            return $this->encodeFile($rows);
        });
    }

    /** @return array<string, mixed> */
    private function decodeFile(?string $contents): array
    {
        $decoded = $contents === null ? null : json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function encodeFile(array $rows): string
    {
        return json_encode(['schema_version' => 1, 'pullers' => $rows], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @param array<string, mixed> $row */
    private function keyFromArray(array $row): PullerKey
    {
        return new PullerKey(
            keyId: (string) $row['key_id'],
            secretHash: (string) $row['secret_hash'],
            enabled: (bool) $row['enabled'],
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            expiresAt: isset($row['expires_at']) ? new DateTimeImmutable((string) $row['expires_at']) : null,
            lastUsedAt: isset($row['last_used_at']) ? new DateTimeImmutable((string) $row['last_used_at']) : null,
        );
    }

    /** @param array<string, mixed> $row */
    private function pullerFromArray(array $row): Puller
    {
        $keys = [];
        foreach (is_array($row['keys'] ?? null) ? $row['keys'] : [] as $rawKey) {
            if (is_array($rawKey)) {
                $keys[] = $this->keyFromArray($rawKey);
            }
        }

        return new Puller(
            id: (string) $row['id'],
            label: (string) $row['label'],
            enabled: (bool) $row['enabled'],
            scopes: $this->strings($row['scopes'] ?? []),
            groups: $this->strings($row['groups'] ?? []),
            eventKinds: array_map(EventKind::from(...), $this->strings($row['event_kinds'] ?? [])),
            rateLimitPerMinute: isset($row['rate_limit_per_minute']) ? (int) $row['rate_limit_per_minute'] : null,
            keys: $keys,
            lastSeenAt: isset($row['last_seen_at']) ? new DateTimeImmutable((string) $row['last_seen_at']) : null,
            lastCursor: isset($row['last_cursor']) ? (int) $row['last_cursor'] : null,
            lastKeyId: isset($row['last_key_id']) ? (string) $row['last_key_id'] : null,
        );
    }

    // Last-seen values come from the stored row, never from the object an admin command read earlier, so a stale save cannot rewind them.
    /**
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function pullerToArray(Puller $puller, ?array $existing): array
    {
        $existingKeys = [];
        foreach (is_array($existing['keys'] ?? null) ? $existing['keys'] : [] as $rawKey) {
            if (is_array($rawKey)) {
                $existingKeys[(string) $rawKey['key_id']] = $rawKey;
            }
        }

        $keys = [];
        foreach ($puller->keys as $key) {
            $keys[] = [
                'key_id' => $key->keyId,
                'secret_hash' => $key->secretHash,
                'enabled' => $key->enabled,
                'created_at' => $key->createdAt->format(DateTimeInterface::ATOM),
                'expires_at' => $key->expiresAt?->format(DateTimeInterface::ATOM),
                'last_used_at' => isset($existingKeys[$key->keyId]) ? ($existingKeys[$key->keyId]['last_used_at'] ?? null) : $key->lastUsedAt?->format(DateTimeInterface::ATOM),
            ];
        }

        return [
            'id' => $puller->id,
            'label' => $puller->label,
            'enabled' => $puller->enabled,
            'scopes' => $puller->scopes,
            'groups' => $puller->groups,
            'event_kinds' => array_map(static fn(EventKind $kind): string => $kind->value, $puller->eventKinds),
            'rate_limit_per_minute' => $puller->rateLimitPerMinute,
            'last_seen_at' => $existing === null ? $puller->lastSeenAt?->format(DateTimeInterface::ATOM) : ($existing['last_seen_at'] ?? null),
            'last_cursor' => $existing === null ? $puller->lastCursor : ($existing['last_cursor'] ?? null),
            'last_key_id' => $existing === null ? $puller->lastKeyId : ($existing['last_key_id'] ?? null),
            'keys' => $keys,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $data): array
    {
        $rows = $data['pullers'] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /** @return string[] */
    private function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(strval(...), $value)) : [];
    }
}
