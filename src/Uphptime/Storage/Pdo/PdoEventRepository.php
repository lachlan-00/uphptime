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
use Uphptime\Notification\NotificationEvent;
use Uphptime\Storage\EventRepositoryInterface;

// Events in one append-only table; pruneBefore() always keeps the newest row, so MAX(id) never goes backwards and ids are never reused.
final class PdoEventRepository implements EventRepositoryInterface
{
    use PdoAccess;

    public function __construct(
        private readonly PDO $pdo,
        private readonly SqlDialect $dialect,
    ) {}

    public function after(int $afterId, int $limit): array
    {
        $rows = $this->query(sprintf('SELECT * FROM events WHERE id > ? ORDER BY id ASC LIMIT %d', max(0, $limit)), [$afterId]);

        return array_map($this->hydrate(...), $rows);
    }

    public function append(NotificationEvent $event): NotificationEvent
    {
        try {
            $this->rawExecute(
                'INSERT INTO events (kind, site_id, site_name, groups_json, occurred_at, down_since, duration_seconds, error, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $event->kind->value,
                    $event->siteId,
                    $event->siteName,
                    json_encode($event->groups, JSON_THROW_ON_ERROR),
                    PdoTimestamp::format($event->occurredAt),
                    $event->downSince instanceof DateTimeImmutable ? PdoTimestamp::format($event->downSince) : null,
                    $event->durationSeconds,
                    $event->error,
                    $event->source,
                ],
            );

            $id = (int) $this->pdo->lastInsertId($this->dialect->name() === 'pgsql' ? 'events_id_seq' : null);
        } catch (PDOException $pdoException) {
            PdoExceptionTranslator::translate($pdoException);
        }

        return $event->withId($id);
    }

    public function lastForSite(string $siteId): ?NotificationEvent
    {
        $rows = $this->query('SELECT * FROM events WHERE site_id = ? ORDER BY id DESC LIMIT 1', [$siteId]);

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    public function latestId(): int
    {
        $rows = $this->query('SELECT MAX(id) AS latest_id FROM events');

        return (int) ($rows[0]['latest_id'] ?? 0);
    }

    public function pruneBefore(DateTimeImmutable $cutoff): int
    {
        try {
            $statement = $this->pdo->prepare('DELETE FROM events WHERE occurred_at < ? AND id <> (SELECT newest.id FROM (SELECT MAX(id) AS id FROM events) newest)');
            $statement->execute([PdoTimestamp::format($cutoff)]);

            return $statement->rowCount();
        } catch (PDOException $pdoException) {
            PdoExceptionTranslator::translate($pdoException);
        }
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): NotificationEvent
    {
        $groups = json_decode((string) $row['groups_json'], true);

        return new NotificationEvent(
            id: (int) $row['id'],
            kind: EventKind::from((string) $row['kind']),
            siteId: (string) $row['site_id'],
            siteName: (string) $row['site_name'],
            groups: is_array($groups) ? array_values(array_map(strval(...), $groups)) : [],
            occurredAt: PdoTimestamp::parse((string) $row['occurred_at']),
            downSince: $row['down_since'] !== null ? PdoTimestamp::parse((string) $row['down_since']) : null,
            durationSeconds: $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
            error: $row['error'] !== null ? (string) $row['error'] : null,
            source: (string) $row['source'],
        );
    }
}
