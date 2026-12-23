<?php
/**
 * Inbound participants (applicant portal side).
 *
 * Inbound (foreign) participants do not follow the outbound pre-registration flow:
 * the administrator adds them on Admin > Inbound Participants and assigns the PSU
 * program. When the admin gives an email, a portal account is created
 * (users.account_type = 'Inbound', linked through inbound_participants.user_id).
 *
 * In the portal an inbound participant sees their PSU program and submits post-program
 * items (narrative report, evaluation, other requested documentation). Outbound pages
 * (programs, apply, applications, documents, forms, travel) are not available to them.
 *
 * Tables: database/migrations/migration_inbound_portal.sql
 */

if (!function_exists('isInboundUser')) {

    define('INBOUND_ACCOUNT_TYPE', 'Inbound');

    /** True when the inbound portal columns exist. */
    function inboundPortalReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = (bool)$pdo->query("SHOW COLUMNS FROM inbound_participants LIKE 'user_id'")->fetchColumn()
                      && (bool)$pdo->query("SHOW COLUMNS FROM post_program_submissions LIKE 'inbound_id'")->fetchColumn();
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** True for portal accounts created for inbound participants. */
    function isInboundUser(array $user): bool {
        return strcasecmp(trim((string)($user['account_type'] ?? '')), INBOUND_ACCOUNT_TYPE) === 0;
    }

    /**
     * The inbound record linked to a portal account, with its PSU program, or null.
     * Adds 'portal_status': upcoming | ongoing | completed (from the arrival/departure dates).
     */
    function inboundRecordForUser(PDO $pdo, int $userId): ?array {
        if (!inboundPortalReady($pdo)) return null;
        $st = $pdo->prepare("
            SELECT i.*, p.program_name, p.description AS program_description,
                   p.start_date AS program_start, p.end_date AS program_end
            FROM inbound_participants i
            LEFT JOIN programs p ON p.id = i.program_id
            WHERE i.user_id = ?
            ORDER BY i.id DESC
            LIMIT 1
        ");
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $today = date('Y-m-d');
        $legacyDone = strcasecmp((string)($row['status'] ?? ''), 'Completed') === 0;
        $row['portal_status'] = ($legacyDone || (!empty($row['departure_date']) && $row['departure_date'] < $today))
            ? 'completed'
            : ((!empty($row['arrival_date']) && $row['arrival_date'] > $today) ? 'upcoming' : 'ongoing');
        $row['display_name'] = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: (string)($row['full_name'] ?? '');
        return $row;
    }

    /**
     * Whether an inbound participant may submit post-program items: [open, reason when closed].
     * Open from the arrival date (or straight away when no arrival date is set).
     */
    function inboundOpenState(array $record): array {
        if (empty($record['arrival_date']) || $record['arrival_date'] <= date('Y-m-d')) return [true, ''];
        return [false, 'Submissions open when your stay at PSU starts on ' . date('M d, Y', strtotime((string)$record['arrival_date'])) . '.'];
    }

    /** Pages an inbound participant can open in the portal. */
    function inboundAllowedPages(): array {
        return ['home', 'post_program', 'notifications', 'profile', 'settings'];
    }
}
