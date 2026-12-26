<?php
/**
 * Shared helpers for outbound PSU participant registration and profile:
 * classification (student / faculty / non-teaching), institutional email,
 * and campus-first program selection backed by the campuses and
 * degree_programs tables (see database/migrations/migration_admin_comments.sql).
 */

if (!defined('PSU_INSTITUTION')) {
    define('PSU_INSTITUTION', 'Pangasinan State University');
    define('PSU_EMAIL_DOMAIN', 'psu.edu.ph');
}

if (!function_exists('participant_types')) {

    /** users.account_type value => label. */
    function participant_types(): array {
        return [
            'Student'      => 'Student',
            'Faculty'      => 'Teaching (Faculty)',
            'Non-teaching' => 'Non-teaching Staff',
        ];
    }

    /**
     * Office / unit typed by the applicant. Accounts created before users.office_unit
     * existed kept a non-teaching office in users.department.
     */
    function psu_user_office(array $user): string {
        $office = trim((string)($user['office_unit'] ?? ''));
        if ($office === '' && participant_type_key($user['account_type'] ?? '') === 'Non-teaching') {
            $office = trim((string)($user['department'] ?? ''));
        }
        return $office;
    }

    /** True when the users table has the office_unit column (database/migrations/migration_client_feedback_dec2026.sql). */
    function psu_has_office_column(PDO $pdo): bool {
        static $has = null;
        if ($has === null) {
            try {
                $has = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'office_unit'")->fetchColumn();
            } catch (Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /** ID number label for a classification. */
    function psu_id_label(string $type): string {
        return $type === 'Student' ? 'Student ID Number' : 'Employee ID Number';
    }

    /** Maps any stored spelling ('non-teaching', 'Non-Teaching', ...) to the canonical value, or '' if unknown. */
    function participant_type_key(?string $type): string {
        $needle = strtolower(trim((string)$type));
        foreach (array_keys(participant_types()) as $key) {
            if (strtolower($key) === $needle) {
                return $key;
            }
        }
        return '';
    }

    /** True when the address is on the PSU institutional domain. */
    function is_psu_institutional_email(string $email): bool {
        $at = strrpos($email, '@');
        return $at !== false && strcasecmp(substr($email, $at + 1), PSU_EMAIL_DOMAIN) === 0;
    }

    /** Admin > Website & Portal Content > Participant detail options (config/site_content_data.php). */
    function psu_year_levels(): array {
        require_once __DIR__ . '/site_content_data.php';
        return site_list('portal_year_levels');
    }

    function psu_faculty_ranks(): array {
        require_once __DIR__ . '/site_content_data.php';
        return site_list('portal_faculty_ranks');
    }

    /** Active campuses: id => campus_name. */
    function psu_active_campuses(PDO $pdo): array {
        $rows = $pdo->query("SELECT id, campus_name FROM campuses WHERE status = 'active' ORDER BY campus_name")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map('strval', $rows);
    }

    /** Active degree programs grouped by campus: campus_id => [program_name, ...]. */
    function psu_programs_by_campus(PDO $pdo): array {
        $grouped = [];
        $rows = $pdo->query("
            SELECT campus_id, program_name FROM degree_programs
            WHERE status = 'active'
            ORDER BY program_name
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $grouped[(int)$row['campus_id']][] = (string)$row['program_name'];
        }
        return $grouped;
    }

    function psu_campus_offers(array $programsByCampus, int $campusId, string $program): bool {
        return $program !== '' && in_array($program, $programsByCampus[$campusId] ?? [], true);
    }
}
