<?php
declare(strict_types=1);

namespace Bulbula\Repositories;

use Bulbula\Core\Database;

/**
 * Append-only listing timeline.
 *
 * Every meaningful inventory event is recorded here so a broker can answer
 * "what happened to this item, when, by whom, and at what price" long after the
 * advertisement itself is gone.
 *
 * There are deliberately no UPDATE or DELETE methods, mirroring
 * AuditLogRepository. Audit logs serve compliance; this table serves the broker
 * record and is readable per listing in the console.
 */
final class ListingHistoryRepository
{
    public const EVENT_CREATED            = 'CREATED';
    public const EVENT_QC_SUBMITTED       = 'QC_SUBMITTED';
    public const EVENT_QC_PASSED          = 'QC_PASSED';
    public const EVENT_QC_RETURNED        = 'QC_RETURNED';
    public const EVENT_QC_REJECTED        = 'QC_REJECTED';
    public const EVENT_PUBLISHED          = 'PUBLISHED';
    public const EVENT_UNPUBLISHED        = 'UNPUBLISHED';
    public const EVENT_RESERVED           = 'RESERVED';
    public const EVENT_RESERVATION_LIFTED = 'RESERVATION_LIFTED';
    public const EVENT_SOLD               = 'SOLD';
    public const EVENT_RENTED             = 'RENTED';
    public const EVENT_WITHDRAWN          = 'WITHDRAWN';
    public const EVENT_EXPIRED            = 'EXPIRED';
    public const EVENT_RELISTED           = 'RELISTED';
    public const EVENT_DETAILS_CORRECTED  = 'DETAILS_CORRECTED';

    /**
     * @param array{publication?:?string,availability?:?string} $from
     * @param array{publication?:?string,availability?:?string} $to
     */
    public function append(
        int $branchId,
        string $eventType,
        array $from,
        array $to,
        string $actorType,
        ?int $actorId,
        ?string $reasonCode = null,
        ?string $notes = null,
        ?float $priceAmount = null,
        ?string $priceCurrency = null
    ): int {
        return Database::insert(
            'INSERT INTO listing_status_history (
                branch_id, event_type,
                from_publication_status, to_publication_status,
                from_availability_status, to_availability_status,
                price_amount, price_currency,
                actor_type, actor_id, reason_code, notes
            ) VALUES (
                :branch, :event,
                :f_pub, :t_pub,
                :f_avail, :t_avail,
                :price, :currency,
                :actor_type, :actor_id, :reason, :notes
            )',
            [
                ':branch'     => $branchId,
                ':event'      => strtoupper($eventType),
                ':f_pub'      => $from['publication'] ?? null,
                ':t_pub'      => $to['publication'] ?? null,
                ':f_avail'    => $from['availability'] ?? null,
                ':t_avail'    => $to['availability'] ?? null,
                ':price'      => $priceAmount,
                ':currency'   => $priceCurrency,
                ':actor_type' => strtoupper($actorType),
                ':actor_id'   => $actorId,
                ':reason'     => $reasonCode,
                ':notes'      => $notes !== null ? mb_substr(trim($notes), 0, 500) : null,
            ]
        );
    }

    public function forListing(int $branchId, int $limit = 100): array
    {
        $safeLimit = max(1, min(250, $limit));
        return Database::fetchAll(
            "SELECT lsh.*, s.full_name AS staff_name
             FROM listing_status_history lsh
             LEFT JOIN staff_users s ON s.id = lsh.actor_id AND lsh.actor_type = 'STAFF'
             WHERE lsh.branch_id = :id
             ORDER BY lsh.id DESC
             LIMIT {$safeLimit}",
            [':id' => $branchId]
        );
    }

    /** Timeline rows for several listings at once (console index, no N+1). */
    public function latestForListings(array $branchIds, int $perListing = 1): array
    {
        $ids = array_values(array_filter(array_map('intval', $branchIds), static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            "SELECT * FROM listing_status_history
             WHERE branch_id IN ({$placeholders})
             ORDER BY id DESC",
            $ids
        );

        $grouped = [];
        foreach ($rows as $row) {
            $branchId = (int) $row['branch_id'];
            if (count($grouped[$branchId] ?? []) >= $perListing) {
                continue;
            }
            $grouped[$branchId][] = $row;
        }
        return $grouped;
    }

    public function countClosedSince(string $since): int
    {
        $row = Database::fetchOne(
            "SELECT COUNT(DISTINCT branch_id) AS total FROM listing_status_history
             WHERE event_type IN ('SOLD','RENTED') AND created_at >= :since",
            [':since' => $since]
        );
        return (int) ($row['total'] ?? 0);
    }
}
