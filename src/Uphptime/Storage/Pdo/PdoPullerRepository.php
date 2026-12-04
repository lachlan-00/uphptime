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

namespace Uphptime\Storage\Pdo;

use DateTimeImmutable;
use PDO;
use PDOException;
use Uphptime\Notification\EventKind;
use Uphptime\Puller\Puller;
use Uphptime\Puller\PullerKey;
use Uphptime\Storage\PullerRepositoryInterface;

// Pullers in one table and their keys in a child table (ON DELETE CASCADE); the last-seen columns are never written by save().
final class PdoPullerRepository implements PullerRepositoryInterface
{
    use PdoAccess;

    public function __construct(
        private readonly PDO $pdo,
        private readonly SqlDialect $dialect,
    ) {}

    public function all(): array
    {
        return array_map($this->hydrate(...), $this->query('SELECT * FROM pullers ORDER BY id ASC'));
    }

    public function find(string $id): ?Puller
    {
        $rows = $this->query('SELECT * FROM pullers WHERE id = ?', [$id]);

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    public function findByKeyId(string $keyId): ?array
    {
        $rows = $this->query('SELECT p.* FROM pullers p INNER JOIN puller_keys k ON k.puller_id = p.id WHERE k.key_id = ?', [$keyId]);
        if ($rows === []) {
            return null;
        }

        $puller = $this->hydrate($rows[0]);
        $key    = $puller->findKey($keyId);

        return $key instanceof PullerKey ? ['puller' => $puller, 'key' => $key] : null;
    }

    // Each UPDATE is a single atomic statement, so concurrent polls and admin edits never see a torn write.
    public function recordSeen(string $pullerId, string $keyId, DateTimeImmutable $at, int $cursor): void
    {
        $when = PdoTimestamp::format($at);

        try {
            $this->pdo->beginTransaction();
            $this->rawExecute('UPDATE pullers SET last_seen_at = ?, last_cursor = ?, last_key_id = ? WHERE id = ?', [$when, $cursor, $keyId, $pullerId]);
            $this->rawExecute('UPDATE puller_keys SET last_used_at = ? WHERE puller_id = ? AND key_id = ?', [$when, $pullerId, $keyId]);
            $this->pdo->commit();
        } catch (PDOException $pdoException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            PdoExceptionTranslator::translate($pdoException);
        }
    }

    public function remove(string $id): void
    {
        $this->execute('DELETE FROM pullers WHERE id = ?', [$id]);
    }

    public function save(Puller $puller): void
    {
        try {
            $this->pdo->beginTransaction();
            $this->upsertPullerRow($puller);
            $this->syncKeys($puller);
            $this->pdo->commit();
        } catch (PDOException $pdoException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            PdoExceptionTranslator::translate($pdoException);
        }
    }

    /** @return string[] */
    private function decodeList(mixed $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? array_values(array_map(strval(...), $decoded)) : [];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Puller
    {
        $pullerId = (string) $row['id'];
        $keys     = array_map(
            $this->keyFromRow(...),
            $this->query('SELECT * FROM puller_keys WHERE puller_id = ? ORDER BY id ASC', [$pullerId]),
        );

        return new Puller(
            id: $pullerId,
            label: (string) $row['label'],
            enabled: $this->dialect->decodeBool($row['enabled']),
            scopes: $this->decodeList($row['scopes_json']),
            groups: $this->decodeList($row['groups_json']),
            eventKinds: array_map(EventKind::from(...), $this->decodeList($row['event_kinds_json'])),
            rateLimitPerMinute: $row['rate_limit_per_minute'] !== null ? (int) $row['rate_limit_per_minute'] : null,
            keys: $keys,
            lastSeenAt: $row['last_seen_at'] !== null ? PdoTimestamp::parse((string) $row['last_seen_at']) : null,
            lastCursor: $row['last_cursor'] !== null ? (int) $row['last_cursor'] : null,
            lastKeyId: $row['last_key_id'] !== null ? (string) $row['last_key_id'] : null,
        );
    }

    /** @param array<string, mixed> $row */
    private function keyFromRow(array $row): PullerKey
    {
        return new PullerKey(
            keyId: (string) $row['key_id'],
            secretHash: (string) $row['secret_hash'],
            enabled: $this->dialect->decodeBool($row['enabled']),
            createdAt: PdoTimestamp::parse((string) $row['created_at']),
            expiresAt: $row['expires_at'] !== null ? PdoTimestamp::parse((string) $row['expires_at']) : null,
            lastUsedAt: $row['last_used_at'] !== null ? PdoTimestamp::parse((string) $row['last_used_at']) : null,
        );
    }

    // Removes keys no longer in the set, then upserts the rest without touching last_used_at.
    private function syncKeys(Puller $puller): void
    {
        $keyIds = array_map(static fn(PullerKey $key): string => $key->keyId, $puller->keys);

        if ($keyIds === []) {
            $this->rawExecute('DELETE FROM puller_keys WHERE puller_id = ?', [$puller->id]);
        } else {
            $this->rawExecute(
                sprintf('DELETE FROM puller_keys WHERE puller_id = ? AND key_id NOT IN (%s)', implode(', ', array_fill(0, count($keyIds), '?'))),
                [$puller->id, ...$keyIds],
            );
        }

        $columns = ['puller_id', 'key_id', 'secret_hash', 'enabled', 'created_at', 'expires_at'];
        $update  = ['secret_hash', 'enabled', 'created_at', 'expires_at'];
        $sql     = sprintf(
            'INSERT INTO puller_keys (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?')),
        ) . $this->dialect->upsertSuffix($columns, ['key_id'], $update);

        foreach ($puller->keys as $key) {
            $this->rawExecute($sql, [
                $puller->id,
                $key->keyId,
                $key->secretHash,
                $key->enabled ? 1 : 0,
                PdoTimestamp::format($key->createdAt),
                $key->expiresAt instanceof DateTimeImmutable ? PdoTimestamp::format($key->expiresAt) : null,
            ]);
        }
    }

    private function upsertPullerRow(Puller $puller): void
    {
        $columns = ['id', 'label', 'enabled', 'scopes_json', 'groups_json', 'event_kinds_json', 'rate_limit_per_minute'];
        $update  = ['label', 'enabled', 'scopes_json', 'groups_json', 'event_kinds_json', 'rate_limit_per_minute'];
        $sql     = sprintf(
            'INSERT INTO pullers (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?')),
        ) . $this->dialect->upsertSuffix($columns, ['id'], $update);

        $this->rawExecute($sql, [
            $puller->id,
            $puller->label,
            $puller->enabled ? 1 : 0,
            json_encode($puller->scopes, JSON_THROW_ON_ERROR),
            json_encode($puller->groups, JSON_THROW_ON_ERROR),
            json_encode(array_map(static fn(EventKind $kind): string => $kind->value, $puller->eventKinds), JSON_THROW_ON_ERROR),
            $puller->rateLimitPerMinute,
        ]);
    }
}
