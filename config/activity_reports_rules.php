<?php
/**
 * config/activity_reports_rules.php: weekly activity reports, shared by
 *   user/user_post_program.php      (participants write one report per week during the program)
 *   admin/admin_activity_reports.php (the office reads them, gives feedback, and sees the final
 *                               post-program submissions of the same participant)
 *
 * Table activity_monitoring (see database/activity_reports.sql):
 *   student_id      = users.id of the participant
 *   application_id  = applications.id (outbound / applied participants)
 *   inbound_id      = inbound_participants.id (inbound visitors)
 *   week_number, report, progress, status (ongoing / completed / delayed),
 *   supervisor_feedback, feedback_at, feedback_by, created_at
 */

if (!function_exists('arReady')) {

    define('AR_MIN_CHARS', 100);
    define('AR_MAX_CHARS', 5000);

    /** The table has the columns this feature needs. */
    function arReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try {
                $cols = $pdo->query("SHOW COLUMNS FROM activity_monitoring")->fetchAll(PDO::FETCH_COLUMN);
                $ready = in_array('application_id', $cols, true) && in_array('inbound_id', $cols, true);
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** Week of the program for a date: week 1 starts on the start date. */
    function arWeekOf(?string $startDate, ?string $date = null): int {
        $start = $startDate ? strtotime($startDate) : false;
        if (!$start) return 1;
        $days = (int)floor((strtotime($date ?? 'today') - $start) / 86400);
        return max(1, intdiv(max(0, $days), 7) + 1);
    }

    /** How far through the program today is, 0-100 (null without dates). */
    function arProgressOf(?string $startDate, ?string $endDate): ?int {
        $s = $startDate ? strtotime($startDate) : false;
        $e = $endDate ? strtotime($endDate) : false;
        if (!$s || !$e || $e <= $s) return null;
        return (int)max(0, min(100, round((strtotime('today') - $s) / ($e - $s) * 100)));
    }

    /** Weekly reports of one participant for one application (or inbound record), newest week first. */
    function arReports(PDO $pdo, int $userId, int $ownerId, bool $inbound = false): array {
        if (!arReady($pdo)) return [];
        $col = $inbound ? 'inbound_id' : 'application_id';
        $st = $pdo->prepare("SELECT * FROM activity_monitoring WHERE student_id = ? AND $col = ? ORDER BY week_number DESC, id DESC");
        $st->execute([$userId, $ownerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Office status of a report: [key, label]. */
    function arStatus(array $r): array {
        $s = strtolower(trim((string)($r['status'] ?? '')));
        if (trim((string)($r['supervisor_feedback'] ?? '')) === '') return ['waiting', 'Waiting for feedback'];
        if ($s === 'delayed')   return ['followup', 'Needs follow-up'];
        if ($s === 'completed') return ['done', 'Completed'];
        return ['ok', 'On track'];
    }
}
