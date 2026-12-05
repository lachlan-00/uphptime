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
use Uphptime\Notification\Delivery;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Storage\DeliveryRepositoryInterface;

// Deliveries in one table, unique per event and channel, and each channel's cursor in a small second table.
final class PdoDeliveryRepository implements DeliveryRepositoryInterface
{
    use PdoAccess;

    private const DUPLICATE_SQLSTATES = ['23000', '23505'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SqlDialect $dialect,
    ) {}

    public function cursor(string $channel): ?int
    {
        $rows = $this->query('SELECT last_event_id FROM delivery_cursors WHERE channel = ?', [$channel]);

        return $rows === [] ? null : (int) $rows[0]['last_event_id'];
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->query(
            sprintf("SELECT * FROM deliveries WHERE status IN ('pending', 'failed') AND next_attempt_at <= ? ORDER BY event_id ASC, id ASC LIMIT %d", max(0, $limit)),
            [PdoTimestamp::format($now)],
        );

        return array_map($this->hydrate(...), $rows);
    }

    public function enqueue(Delivery $delivery): ?Delivery
    {
        try {
            $this->rawExecute(
                'INSERT INTO deliveries (event_id, channel, site_id, status, attempts, next_attempt_at, last_error, created_at, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $delivery->eventId,
                    $delivery->channel,
                    $delivery->siteId,
                    $delivery->status->value,
                    $delivery->attempts,
                    PdoTimestamp::format($delivery->nextAttemptAt),
                    $delivery->lastError,
                    PdoTimestamp::format($delivery->createdAt),
                    $delivery->sentAt instanceof DateTimeImmutable ? PdoTimestamp::format($delivery->sentAt) : null,
                ],
            );

            $id = (int) $this->pdo->lastInsertId($this->dialect->name() === 'pgsql' ? 'deliveries_id_seq' : null);
        } catch (PDOException $pdoException) {
            $sqlstate = is_array($pdoException->errorInfo) ? ($pdoException->errorInfo[0] ?? null) : null;
            if (in_array($sqlstate, self::DUPLICATE_SQLSTATES, true)) {
                return null;
            }

            PdoExceptionTranslator::translate($pdoException);
        }

        return $delivery->withId($id);
    }

    public function find(int $eventId, string $channel): ?Delivery
    {
        $rows = $this->query('SELECT * FROM deliveries WHERE event_id = ? AND channel = ?', [$eventId, $channel]);

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    public function hasUnfinishedBefore(string $channel, string $siteId, int $eventId): bool
    {
        $rows = $this->query(
            "SELECT 1 AS found FROM deliveries WHERE channel = ? AND site_id = ? AND event_id < ? AND status IN ('pending', 'failed') LIMIT 1",
            [$channel, $siteId, $eventId],
        );

        return $rows !== [];
    }

    public function pruneBefore(DateTimeImmutable $cutoff): int
    {
        try {
            $statement = $this->pdo->prepare('DELETE FROM deliveries WHERE created_at < ?');
            $statement->execute([PdoTimestamp::format($cutoff)]);

            return $statement->rowCount();
        } catch (PDOException $pdoException) {
            PdoExceptionTranslator::translate($pdoException);
        }
    }

    public function recent(array $statuses, int $limit): array
    {
        $limit = max(0, $limit);

        if ($statuses === []) {
            $rows = $this->query(sprintf('SELECT * FROM deliveries ORDER BY id DESC LIMIT %d', $limit));
        } else {
            $marks = implode(', ', array_fill(0, count($statuses), '?'));
            $rows  = $this->query(
                sprintf('SELECT * FROM deliveries WHERE status IN (%s) ORDER BY id DESC LIMIT %d', $marks, $limit),
                array_map(static fn(DeliveryStatus $status): string => $status->value, array_values($statuses)),
            );
        }

        return array_map($this->hydrate(...), $rows);
    }

    public function save(Delivery $delivery): void
    {
        $this->execute(
            'UPDATE deliveries SET status = ?, attempts = ?, next_attempt_at = ?, last_error = ?, sent_at = ? WHERE id = ?',
            [
                $delivery->status->value,
                $delivery->attempts,
                PdoTimestamp::format($delivery->nextAttemptAt),
                $delivery->lastError,
                $delivery->sentAt instanceof DateTimeImmutable ? PdoTimestamp::format($delivery->sentAt) : null,
                $delivery->id,
            ],
        );
    }

    public function setCursor(string $channel, int $eventId): void
    {
        $this->execute(
            'INSERT INTO delivery_cursors (channel, last_event_id) VALUES (?, ?)' . $this->dialect->upsertSuffix(['channel', 'last_event_id'], ['channel'], ['last_event_id']),
            [$channel, $eventId],
        );
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Delivery
    {
        return new Delivery(
            id: (int) $row['id'],
            eventId: (int) $row['event_id'],
            channel: (string) $row['channel'],
            siteId: (string) $row['site_id'],
            status: DeliveryStatus::from((string) $row['status']),
            attempts: (int) $row['attempts'],
            nextAttemptAt: PdoTimestamp::parse((string) $row['next_attempt_at']),
            lastError: $row['last_error'] !== null ? (string) $row['last_error'] : null,
            createdAt: PdoTimestamp::parse((string) $row['created_at']),
            sentAt: $row['sent_at'] !== null ? PdoTimestamp::parse((string) $row['sent_at']) : null,
        );
    }
}
