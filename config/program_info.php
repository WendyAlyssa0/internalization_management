<?php
/**
 * Program information for applicants (browse, details, apply).
 * Shared by user/user_program_window.php, user/user_program_detail.php and user/user_apply.php
 * so every page describes a program the same way.
 */
require_once __DIR__ . '/program_eligibility.php';
require_once __DIR__ . '/participant_profile.php';

if (!function_exists('loadEligibleProgram')) {

    /** The program, if it is open and the applicant is eligible; otherwise null. */
    function loadEligibleProgram(PDO $pdo, int $programId, int $userId): ?array {
        $stmt = $pdo->prepare("
            SELECT p.*, c.country_name, partner.institution_name AS partner_institution
            FROM programs p
            INNER JOIN users applicant ON applicant.id = ?
            LEFT JOIN degree_programs degree
                ON degree.campus_id = applicant.campus_id
               AND degree.program_name = applicant.program
            LEFT JOIN countries c ON c.id = p.country_id
            LEFT JOIN partners partner ON partner.id = p.partner_id
            WHERE p.id = ?
              AND p.status IN ('Active', 'Upcoming')
              AND " . programApplicationWindowSql() . "
              AND " . programEligibilitySql() . "
        ");
        $stmt->execute([$userId, $programId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Decodes a JSON list column; returns [] for NULL/invalid values. */
    function programJsonList($value): array {
        if ($value === null || $value === '') return [];
        $list = json_decode((string)$value, true);
        return is_array($list) ? array_values($list) : [];
    }

    /** Eligible participant groups, e.g. ['Students', 'Faculty']. */
    function programParticipantGroups(array $p): array {
        $labels = ['student' => 'Students', 'faculty' => 'Faculty', 'non-teaching' => 'Non-teaching staff'];
        $types = array_map(static fn($t) => strtolower(trim((string)$t)), programJsonList($p['eligible_participant_types'] ?? null));
        if (!$types) {
            $legacy = strtolower(trim((string)($p['eligible_account_type'] ?? '')));
            $types = $legacy === 'both' ? ['student', 'faculty'] : ($legacy !== '' ? [$legacy] : []);
        }
        $out = [];
        foreach ($types as $t) {
            if (isset($labels[$t])) $out[] = $labels[$t];
        }
        return array_values(array_unique($out));
    }

    /** Campus and degree-program restrictions, as readable names. */
    function programEligibilityScope(PDO $pdo, array $p): array {
        $names = static function (PDO $pdo, string $table, string $col, array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids)));
            if (!$ids) return [];
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT $col FROM $table WHERE id IN ($in) ORDER BY $col");
            $st->execute($ids);
            return $st->fetchAll(PDO::FETCH_COLUMN);
        };
        $campuses = $names($pdo, 'campuses', 'campus_name', programJsonList($p['eligible_campuses'] ?? null));
        $degrees  = $names($pdo, 'degree_programs', 'program_name', programJsonList($p['eligible_degree_programs'] ?? null));
        $dept = trim((string)($p['eligible_department'] ?? ''));
        if (!$degrees && $dept !== '' && strcasecmp($dept, 'All Departments') !== 0) {
            $degrees = array_map('trim', explode(',', $dept));
        }
        return ['campuses' => $campuses, 'degree_programs' => $degrees];
    }

    /** Program type(s), e.g. ['Student Exchange']. */
    function programTypeList(array $p): array {
        $types = array_filter(array_map('strval', programJsonList($p['program_types'] ?? null)));
        if (!$types && trim((string)($p['program_type'] ?? '')) !== '') {
            $types = [trim((string)$p['program_type'])];
        }
        return array_values(array_unique($types));
    }

    /** "3 months", "2 weeks", "5 days" or null. */
    function programDuration(?string $start, ?string $end): ?string {
        if (!$start || !$end) return null;
        try {
            $a = new DateTimeImmutable($start);
            $b = new DateTimeImmutable($end);
        } catch (Exception $e) {
            return null;
        }
        if ($b < $a) return null;
        $days = (int)$a->diff($b)->days + 1;
        if ($days < 14) return $days . ($days === 1 ? ' day' : ' days');
        if ($days < 60) return (int)round($days / 7) . ' weeks';
        $months = (int)round($days / 30.4);
        return $months . ($months === 1 ? ' month' : ' months');
    }

    /** Slots: ['total','taken','left'], or null when the program sets no limit. Approved, traveling and completed applications use a slot. */
    function programSlots(PDO $pdo, array $p): ?array {
        $total = (int)($p['slots'] ?? 0);
        if ($total <= 0) return null;
        $st = $pdo->prepare("SELECT COUNT(*) FROM applications WHERE program_id = ? AND status IN ('approved','traveling','completed')");
        $st->execute([(int)$p['id']]);
        $taken = (int)$st->fetchColumn();
        return ['total' => $total, 'taken' => $taken, 'left' => max(0, $total - $taken)];
    }

    /** 'student' | 'faculty' | 'non-teaching' for program_requirements.applicant_type. */
    function applicantTypeKey(array $user): string {
        return strtolower(participant_type_key($user['account_type'] ?? '') ?: 'Student');
    }

    /** Requirements that apply to this applicant type (rows with no type apply to everyone). */
    function programRequirementsFor(PDO $pdo, int $programId, string $typeKey): array {
        /* Template: the requirement's own file, else its linked form from the Forms library */
        require_once __DIR__ . '/application_documents.php';
        [$tplCols, $tplJoin] = appDocTemplateSql($pdo, 'pr');
        $withApp = prCol('pr', 'submit_with_application', '0');
        $st = $pdo->prepare("
            SELECT pr.id, pr.is_required, $withApp AS submit_with_application,
                   $tplCols,
                   " . appDocReqNameSql('pr', 'r') . " AS requirement_name,
                   " . appDocReqDescSql('pr', 'r') . " AS description
            FROM program_requirements pr
            /* LEFT JOIN: requirements without a Requirements-library row are still shown
               in the program window and on the Apply form */
            LEFT JOIN requirements r ON r.id = pr.requirement_id
            $tplJoin
            WHERE pr.program_id = ?
              AND " . appDocTypeSql('pr', $typeKey) . "
            ORDER BY submit_with_application DESC, pr.is_required DESC, requirement_name
        ");
        $st->execute([$programId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Everything an applicant sees about a program, ready to display or send as JSON. */
    function programInfo(PDO $pdo, array $p, string $typeKey): array {
        $scope = programEligibilityScope($pdo, $p);
        $reqs  = programRequirementsFor($pdo, (int)$p['id'], $typeKey);
        return [
            'id'                  => (int)$p['id'],
            'program_name'        => (string)$p['program_name'],
            'description'         => (string)($p['description'] ?? ''),
            'country_name'        => $p['country_name'] ?? null,
            'partner_institution' => $p['partner_institution'] ?? null,
            'types'               => programTypeList($p),
            'nature'              => trim((string)($p['nature_of_partnership'] ?? '')) ?: null,
            'participant_groups'  => programParticipantGroups($p),
            'eligible_campuses'   => $scope['campuses'],
            'eligible_degrees'    => $scope['degree_programs'],
            'start_date'          => $p['start_date'] ?? null,
            'end_date'            => $p['end_date'] ?? null,
            'duration'            => programDuration($p['start_date'] ?? null, $p['end_date'] ?? null),
            'application_start'   => $p['application_start_date'] ?? null,
            'application_end'     => $p['application_end_date'] ?? null,
            'slots'               => programSlots($pdo, $p),
            'requirements'        => array_map(static fn($r) => [
                'id'                      => (int)$r['id'],
                'requirement_name'        => (string)$r['requirement_name'],
                'description'             => (string)($r['description'] ?? ''),
                'is_required'             => (bool)$r['is_required'],
                'submit_with_application' => (bool)$r['submit_with_application'],
                'template_path'           => $r['template_file'] ?? null,
                'form_name'               => $r['form_name'] ?? null,
            ], $reqs),
        ];
    }
}