<?php
/**
 * admin/admin_report_data.php: the numbers of the Dashboard and the Reports page, in one place,
 * so both always show the same totals.
 *
 *   reportFilters($_GET)            campus, school year, direction, group (a Campus Coordinator always gets their campus)
 *   reportPeople($pdo, $f)          one row per application, plus one per inbound participant
 *   reportGet($pdo, $type, $f)      one report: title and its tables (used for PDF and Excel)
 *   reportExcel($report, $file)     sends a report as an Excel file
 */
require_once __DIR__ . '/admin_role_helpers.php';

const REPORT_MOVING = ['approved', 'traveling', 'completed'];   // passed approval = in mobility

/* ---------- Small helpers ---------- */
function reportRows(PDO $pdo, string $sql, array $args = []): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('report: ' . $e->getMessage());   // an older database without this table shows an empty list
        return [];
    }
}
function reportDate($value): string
{
    $time = $value ? strtotime((string)$value) : false;
    return $time ? date('M j, Y', $time) : '';
}
/* August to July: a date in December 2026 is school year 2026-2027 */
function reportYear($value): string
{
    $time = $value ? strtotime((string)$value) : false;
    if (!$time) return '';
    $start = (int)date('Y', $time) - ((int)date('n', $time) < 8 ? 1 : 0);
    return $start . '-' . ($start + 1);
}
function reportGroup($value): string
{
    $key = str_replace([' ', '_'], '-', strtolower(trim((string)$value)));
    return ['faculty' => 'Faculty', 'non-teaching' => 'Non-teaching', 'nonteaching' => 'Non-teaching', 'staff' => 'Non-teaching'][$key] ?? 'Student';
}
/* How many rows have each value of $key: ['Bayambang' => 5, ...], the biggest first */
function reportCountBy(array $rows, string $key): array
{
    $out = [];
    foreach ($rows as $row) $out[$row[$key]] = ($out[$row[$key]] ?? 0) + 1;
    arsort($out);
    return $out;
}
function reportCampuses(PDO $pdo): array
{
    return array_column(reportRows($pdo, 'SELECT id, campus_name FROM campuses ORDER BY campus_name'), 'campus_name', 'id');
}

/* ---------- Filters ---------- */
function reportFilters(array $in): array
{
    $own = adminCampusId();
    return [
        'campus' => $own > 0 ? $own : max(0, (int)($in['campus'] ?? 0)),
        'year'   => preg_match('/^\d{4}-\d{4}$/', (string)($in['year'] ?? '')) ? (string)$in['year'] : '',
        'dir'    => in_array($in['dir'] ?? '', ['Outbound', 'Inbound'], true) ? $in['dir'] : '',
        'group'  => in_array($in['group'] ?? '', ['Student', 'Faculty', 'Non-teaching'], true) ? $in['group'] : '',
    ];
}

/* ---------- People ---------- */
function reportPeople(PDO $pdo, array $f): array
{
    $campusNames = reportCampuses($pdo);
    $rows = [];

    foreach (reportRows($pdo, "
        SELECT a.id, a.applicant_id, a.status, a.participant_type, a.school_year, a.semester, a.created_at,
               COALESCE(NULLIF(TRIM(a.mobility_type), ''), NULLIF(TRIM(p.mobility_direction), ''), 'Outbound') AS dir,
               TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name, u.email, u.account_type, u.campus_id,
               p.program_name, p.start_date, p.end_date, c.country_name, pr.institution_name
        FROM applications a
        LEFT JOIN users u ON u.id = a.applicant_id
        LEFT JOIN programs p ON p.id = a.program_id
        LEFT JOIN countries c ON c.id = p.country_id
        LEFT JOIN partners pr ON pr.id = p.partner_id
        WHERE 1 = 1" . adminCampusSql('a.applicant_id', (int)$f['campus']) . "
        ORDER BY a.created_at DESC, a.id DESC") as $a) {
        $status = strtolower(trim((string)$a['status']));
        if (in_array($status, ['', 'pending'], true)) $status = 'submitted';
        $rows[] = [
            'id'      => (int)$a['id'],
            'person'  => 'u' . (int)$a['applicant_id'],
            'user_id' => (int)$a['applicant_id'],
            'name'    => $a['name'] !== '' ? $a['name'] : 'Unknown',
            'email'   => (string)$a['email'],
            'group'   => reportGroup($a['participant_type'] ?: $a['account_type']),
            'campus'  => $campusNames[(int)$a['campus_id']] ?? 'No campus',
            'dir'     => strtolower((string)$a['dir']) === 'inbound' ? 'Inbound' : 'Outbound',
            'status'  => $status,
            'label'   => adminAppStatus($status)[0],
            'program' => $a['program_name'] ?: 'No program',
            'country' => $a['country_name'] ?: 'Not set',
            'school'  => $a['institution_name'] ?: 'Not set',
            'year'    => preg_match('/^\d{4}-\d{4}$/', (string)$a['school_year']) ? $a['school_year'] : reportYear($a['created_at']),
            'term'    => (string)$a['semester'],
            'date'    => $a['created_at'],
            'start'   => $a['start_date'],
            'end'     => $a['end_date'],
        ];
    }

    /* Recorded by the office on the Inbound Participants page. Their campus is the campus of the program. */
    $today = date('Y-m-d');
    $campusOf = "(SELECT CASE WHEN " . adminProgramCampusText('ip') . " REGEXP '^,[0-9]+,$' THEN TRIM(BOTH ',' FROM " . adminProgramCampusText('ip') . ") ELSE 0 END FROM programs ip WHERE ip.id = i.program_id)";
    foreach (reportRows($pdo, "
        SELECT i.*, p.program_name, $campusOf AS campus_id
        FROM inbound_participants i
        LEFT JOIN programs p ON p.id = i.program_id
        WHERE 1 = 1" . adminInboundSql('i', adminCampusId() > 0 ? -1 : (int)$f['campus']) . "
        ORDER BY i.created_at DESC, i.id DESC") as $i) {
        $left   = strtolower((string)$i['status']) === 'completed' || (!empty($i['departure_date']) && $i['departure_date'] < $today);
        $here   = !empty($i['arrived_at']) || (!empty($i['arrival_date']) && $i['arrival_date'] <= $today);
        $status = $left ? 'completed' : ($here ? 'traveling' : 'approved');
        $rows[] = [
            'id'      => (int)$i['id'],
            'person'  => 'i' . (int)$i['id'],
            'user_id' => (int)($i['user_id'] ?? 0),
            'name'    => trim($i['first_name'] . ' ' . $i['last_name']) ?: (string)($i['full_name'] ?? 'Unknown'),
            'email'   => (string)($i['email'] ?? ''),
            'group'   => reportGroup($i['participant_type']),
            'campus'  => $campusNames[(int)$i['campus_id']] ?? 'No campus',
            'dir'     => 'Inbound',
            'status'  => $status,
            'label'   => ['completed' => 'Completed', 'traveling' => 'At PSU', 'approved' => 'Coming'][$status],
            'program' => $i['program_name'] ?: 'No program',
            'country' => ($i['country_name'] ?? '') ?: 'Not set',
            'school'  => (($i['home_institution'] ?? '') ?: ($i['institution'] ?? '')) ?: 'Not set',
            'year'    => reportYear($i['arrival_date'] ?: $i['created_at']),
            'term'    => '',
            'date'    => $i['created_at'],
            'start'   => $i['arrival_date'],
            'end'     => $i['departure_date'],
        ];
    }

    return array_values(array_filter($rows, static fn($r) =>
        ($f['year'] === '' || $r['year'] === $f['year'])
        && ($f['dir'] === '' || $r['dir'] === $f['dir'])
        && ($f['group'] === '' || $r['group'] === $f['group'])));
}
function reportMoving(array $people): array
{
    return array_values(array_filter($people, static fn($r) => in_array($r['status'], REPORT_MOVING, true)));
}

/* ---------- Programs and partners ---------- */
function reportPrograms(PDO $pdo, array $f): array
{
    $rows = reportRows($pdo, "
        SELECT p.*, c.country_name, pr.institution_name,
               (SELECT COUNT(*) FROM applications a WHERE a.program_id = p.id" . adminCampusSql('a.applicant_id', (int)$f['campus']) . ") AS applicants,
               (SELECT COUNT(*) FROM applications a WHERE a.program_id = p.id AND LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')" . adminCampusSql('a.applicant_id', (int)$f['campus']) . ") AS approved
        FROM programs p
        LEFT JOIN countries c ON c.id = p.country_id
        LEFT JOIN partners pr ON pr.id = p.partner_id
        WHERE 1 = 1" . adminProgramSql('p', (int)$f['campus']) . "
        ORDER BY p.program_name");
    $out = [];
    foreach ($rows as $p) {
        $for = json_decode((string)($p['eligible_participant_types'] ?? ''), true);
        $for = is_array($for) && $for ? array_map('reportGroup', $for)
             : (($p['eligible_account_type'] ?? '') === 'Both' ? ['Student', 'Faculty'] : [reportGroup($p['eligible_account_type'] ?? '')]);
        $dir = strtolower(trim((string)$p['mobility_direction'])) === 'inbound' ? 'Inbound' : 'Outbound';
        if ($f['dir'] !== '' && $dir !== $f['dir']) continue;
        if ($f['group'] !== '' && !in_array($f['group'], $for, true)) continue;
        if ($f['year'] !== '' && $p['start_date'] && reportYear($p['start_date']) !== $f['year']) continue;
        $last = ($p['application_end_date'] ?? null) ?: ($p['end_date'] ?? null);
        $out[] = [
            'name' => $p['program_name'], 'dir' => $dir, 'for' => array_values(array_unique($for)), 'country' => $p['country_name'] ?: 'Not set',
            'partner' => $p['institution_name'] ?: 'No partner', 'status' => $p['status'] ?: 'Not set',
            'open' => strtolower((string)$p['status']) === 'active' && (!$last || $last >= date('Y-m-d')),
            'start' => $p['start_date'] ?? null, 'end' => $p['end_date'] ?? null, 'last' => $p['application_end_date'] ?? null,
            'slots' => (int)($p['slots'] ?? 0), 'applicants' => (int)$p['applicants'], 'approved' => (int)$p['approved'],
        ];
    }
    return $out;
}

/* The state of an agreement: [text, colour class of .u-tag] */
function reportAgreement($expiry): array
{
    if (!$expiry || !strtotime((string)$expiry)) return ['No end date', 'is-off'];
    if ($expiry < date('Y-m-d')) return ['Ended', 'is-bad'];
    if ($expiry <= date('Y-m-d', strtotime('+6 months'))) return ['Ends soon', 'is-wait'];
    return ['Valid', 'is-ok'];
}
function reportPartners(PDO $pdo): array
{
    return array_map(static fn($p) => $p + ['agreement' => reportAgreement($p['expiry_date'])[0], 'country' => $p['country_name'] ?: 'Not set'],
        reportRows($pdo, "
            SELECT pr.id, pr.institution_name, pr.status, pr.expiry_date, c.country_name, t.agreement_name
            FROM partners pr
            LEFT JOIN countries c ON c.id = pr.country_id
            LEFT JOIN agreement_types t ON t.id = pr.agreement_type_id
            ORDER BY pr.institution_name"));
}

/* ---------- The reports: type => [name, what is inside, icon] ---------- */
function reportList(): array
{
    return [
        'mobility'     => ['Mobility', 'Inbound and outbound participants', 'fa-plane-departure'],
        'participants' => ['Participants', 'Names, campus, group and status', 'fa-users'],
        'programs'     => ['Programs', 'Slots, dates and applicants', 'fa-book'],
        'partners'     => ['Partners', 'Agreements and end dates', 'fa-building-columns'],
        'campus'       => ['Campus activity', 'Totals of each campus', 'fa-school'],
        'evaluation'   => ['Evaluation', 'Yearly results', 'fa-chart-column'],
        'narrative'    => ['Narrative', 'Weekly reports and replies', 'fa-file-lines'],
        'pictures'     => ['Photos', 'Pictures as proof', 'fa-images'],
    ];
}

/* Weekly reports of the people in the filter */
function reportWeekly(PDO $pdo, array $f): array
{
    $people = [];
    foreach (reportPeople($pdo, $f) as $r) if ($r['user_id'] > 0) $people[$r['user_id']] ??= $r;
    $rows = [];
    foreach (reportRows($pdo, "
        SELECT am.*, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name
        FROM activity_monitoring am LEFT JOIN users u ON u.id = am.student_id
        ORDER BY name, am.student_id, am.week_number, am.created_at") as $w) {
        $who = $people[(int)$w['student_id']] ?? null;
        if (!$who && array_filter($f)) continue;   // another campus, year, direction or group
        $state = strtolower(trim((string)$w['status']));
        $done  = max(0, min(100, (int)$w['progress']));
        $rows[] = [
            'name' => $w['name'] !== '' ? $w['name'] : 'Unknown', 'campus' => $who['campus'] ?? 'No campus', 'program' => $who['program'] ?? 'No program',
            'week' => (int)$w['week_number'], 'date' => $w['created_at'], 'report' => trim((string)$w['report']), 'reply' => trim((string)$w['supervisor_feedback']),
            'progress' => $done, 'status' => ($state === 'completed' || $done >= 100) ? 'Completed' : ($state === 'delayed' ? 'Delayed' : 'Ongoing'),
        ];
    }
    return $rows;
}

/* Pictures: only files inside uploads/. Returns [full path => folder name in the ZIP] */
function reportPictures(PDO $pdo, array $f): array
{
    $root    = realpath(__DIR__ . '/..');
    $uploads = realpath(__DIR__ . '/../uploads');
    if (!$root || !$uploads) return [];

    /* table => [columns that may hold a picture, column with the person] */
    $sources = [
        'activity_monitoring'      => [['photo_path', 'image_path', 'attachment_path', 'attachment', 'file_path', 'proof_path', 'photo', 'photos'], 'student_id'],
        'activity_reports'         => [['photo_path', 'image_path', 'picture', 'photo', 'photos', 'file_path', 'attachment_path'], ''],
        'activity_report_photos'   => [['file_path', 'photo_path', 'image_path'], ''],
        'activity_photos'          => [['file_path', 'photo_path', 'image_path'], ''],
        'post_program_submissions' => [['file_path'], 'user_id'],
        'documents'                => [['file_path'], 'user_id'],
        'announcements'            => [['image_path', 'photo_path', 'image', 'file_path'], ''],
    ];
    $filtered = (bool)array_filter($f);
    $people = $filtered ? array_filter(array_unique(array_column(reportPeople($pdo, $f), 'user_id'))) : [];

    $files = [];
    foreach ($sources as $table => [$columns, $personColumn]) {
        $have = array_map('strtolower', array_column(reportRows($pdo, "SHOW TABLES LIKE '$table'") ? reportRows($pdo, "SHOW COLUMNS FROM `$table`") : [], 'Field'));
        if (!$have) continue;
        $byPerson = $personColumn !== '' && in_array($personColumn, $have, true);
        if ($filtered && (!$byPerson || !$people)) continue;   // these pictures belong to no person
        $only = $filtered ? " AND `$personColumn` IN (" . implode(',', array_map('intval', $people)) . ')' : '';
        foreach (array_intersect($columns, $have) as $column) {
            foreach (reportRows($pdo, "SELECT `$column` AS p FROM `$table` WHERE `$column` IS NOT NULL AND `$column` <> ''$only") as $row) {
                $list = json_decode((string)$row['p'], true);
                foreach (is_array($list) ? $list : preg_split('/[,;\n]+/', (string)$row['p']) as $one) {
                    $rel = is_string($one) ? ltrim(str_replace('\\', '/', trim($one)), '/') : '';
                    if (!preg_match('~\.(jpe?g|png|gif|webp)$~i', $rel) || preg_match('~(^|/)\.\.(/|$)~', $rel)) continue;
                    foreach ([$root . '/' . $rel, $uploads . '/' . preg_replace('~^uploads/~', '', $rel)] as $try) {
                        $full = realpath($try);
                        if ($full && str_starts_with($full, $uploads . DIRECTORY_SEPARATOR) && is_file($full)) { $files[$full] = $table; break; }
                    }
                }
            }
        }
    }
    return $files;
}

/* How many records a report has with these filters */
function reportCount(PDO $pdo, string $type, array $f): int
{
    return match ($type) {
        'mobility'     => count(reportMoving(reportPeople($pdo, $f))),
        'participants', 'evaluation' => count(reportPeople($pdo, $f)),
        'programs'     => count(reportPrograms($pdo, $f)),
        'partners'     => count(reportPartners($pdo)),
        'campus'       => count(reportGet($pdo, 'campus', $f)['tables'][0][2]),
        'narrative'    => count(reportWeekly($pdo, $f)),
        'pictures'     => count(reportPictures($pdo, $f)),
        default        => 0,
    };
}

/* One report: ['title', 'tables' => [[heading, columns, rows], ...]] */
function reportGet(PDO $pdo, string $type, array $f): array
{
    $title  = (reportList()[$type][0] ?? 'Report') . ' report';
    $people = in_array($type, ['mobility', 'participants', 'campus', 'evaluation'], true) ? reportPeople($pdo, $f) : [];
    $moving = reportMoving($people);
    $groups = ['Student', 'Faculty', 'Non-teaching'];
    $tables = [];
    $countTable = static function (string $heading, string $column, array $counts) use (&$tables): void {
        $tables[] = [$heading, [$column, 'Total'], array_map(static fn($k, $n) => [(string)$k, $n], array_keys($counts), $counts)];
    };

    if ($type === 'mobility') {
        $sum = [];
        foreach ($moving as $r) {
            $sum[$r['campus']] ??= array_fill_keys(['Outbound Student', 'Outbound Faculty', 'Outbound Non-teaching', 'Inbound Student', 'Inbound Faculty', 'Inbound Non-teaching'], 0);
            $sum[$r['campus']][$r['dir'] . ' ' . $r['group']]++;
        }
        ksort($sum);
        $tables[] = ['By campus', ['Campus', 'Outbound students', 'Outbound faculty', 'Outbound non-teaching', 'Inbound students', 'Inbound faculty', 'Inbound non-teaching', 'Total'],
            array_map(static fn($c, $n) => array_merge([$c], array_values($n), [array_sum($n)]), array_keys($sum), $sum)];
        $countTable('By country', 'Country', reportCountBy($moving, 'country'));
        $tables[] = ['People', ['Name', 'Direction', 'Group', 'Campus', 'Program', 'Country', 'Status'],
            array_map(static fn($r) => [$r['name'], $r['dir'], $r['group'], $r['campus'], $r['program'], $r['country'], $r['label']], $moving)];
    } elseif ($type === 'participants') {
        $tables[] = ['Participants', ['Name', 'Email', 'Group', 'Campus', 'Direction', 'Program', 'School year', 'Status', 'Recorded'],
            array_map(static fn($r) => [$r['name'], $r['email'], $r['group'], $r['campus'], $r['dir'], $r['program'], $r['year'], $r['label'], reportDate($r['date'])], $people)];
    } elseif ($type === 'programs') {
        $tables[] = ['Programs', ['Program', 'Direction', 'For', 'Partner', 'Country', 'Status', 'Starts', 'Ends', 'Apply until', 'Slots', 'Applicants', 'Approved'],
            array_map(static fn($p) => [$p['name'], $p['dir'], implode(', ', $p['for']), $p['partner'], $p['country'], $p['status'], reportDate($p['start']), reportDate($p['end']),
                reportDate($p['last']), $p['slots'] ?: '', $p['applicants'], $p['approved']], reportPrograms($pdo, $f))];
    } elseif ($type === 'partners') {
        $partners = reportPartners($pdo);
        $tables[] = ['Partners', ['Institution', 'Country', 'Agreement', 'End date', 'State', 'On the website'],
            array_map(static fn($p) => [$p['institution_name'], $p['country'], (string)$p['agreement_name'], reportDate($p['expiry_date']), $p['agreement'],
                strtolower((string)$p['status']) === 'active' ? 'Yes' : 'No'], $partners)];
        $countTable('By country', 'Country', reportCountBy($partners, 'country'));
    } elseif ($type === 'campus') {
        $sum = [];
        foreach (reportCampuses($pdo) as $id => $name) if (!$f['campus'] || $f['campus'] === (int)$id) $sum[$name] = [0, 0, 0, 0, 0, 0];
        $place = ['submitted' => 1, 'under_review' => 1, 'approved' => 2, 'traveling' => 3, 'completed' => 4, 'rejected' => 5];
        foreach ($people as $r) {
            $sum[$r['campus']] ??= [0, 0, 0, 0, 0, 0];
            $sum[$r['campus']][0]++;
            if (isset($place[$r['status']])) $sum[$r['campus']][$place[$r['status']]]++;
        }
        $tables[] = ['Campus activity', ['Campus', 'All', 'To review', 'Approved', 'Traveling', 'Completed', 'Not approved'],
            array_map(static fn($c, $n) => array_merge([$c], $n), array_keys($sum), $sum)];
    } elseif ($type === 'evaluation') {
        $programs = reportPrograms($pdo, $f);
        $partners = reportPartners($pdo);
        $decided  = count(array_filter($people, static fn($r) => in_array($r['status'], [...REPORT_MOVING, 'rejected'], true)));
        $done     = count(array_filter($people, static fn($r) => $r['status'] === 'completed'));
        $tables[] = ['Overview', ['Result', 'Total'], [
            ['Partner institutions', count($partners)], ['Programs', count($programs)], ['Programs open now', count(array_filter($programs, static fn($p) => $p['open']))],
            ['Applications and inbound records', count($people)], ['In mobility (approved, traveling, completed)', count($moving)], ['Completed', $done],
            ['Approval rate', $decided ? round(count($moving) / $decided * 100) . '%' : 'None yet'],
        ]];
        $rows = [];
        foreach (['Outbound', 'Inbound'] as $dir) {
            $n = array_map(static fn($g) => count(array_filter($moving, static fn($r) => $r['dir'] === $dir && $r['group'] === $g)), $groups);
            $rows[] = array_merge([$dir], $n, [array_sum($n)]);
        }
        $tables[] = ['People in mobility', ['Direction', 'Students', 'Faculty', 'Non-teaching', 'Total'], $rows];
        $countTable('By status', 'Status', reportCountBy($people, 'label'));
        $countTable('By school year', 'School year', reportCountBy($people, 'year'));
        $countTable('Partners by country', 'Country', reportCountBy($partners, 'country'));
    } elseif ($type === 'narrative') {
        $tables[] = ['Weekly reports', ['Name', 'Campus', 'Program', 'Week', 'Date', 'Progress', 'Status', 'Report', 'Reply of the office'],
            array_map(static fn($w) => [$w['name'], $w['campus'], $w['program'], $w['week'], reportDate($w['date']), $w['progress'] . '%', $w['status'], $w['report'], $w['reply']], reportWeekly($pdo, $f))];
    }
    return ['title' => $title, 'tables' => $tables];
}

/* "Bayambang Campus, 2026-2027, Outbound, Faculty": written under the title of a file */
function reportFilterText(PDO $pdo, array $f): string
{
    return implode(', ', array_filter([
        $f['campus'] ? (reportCampuses($pdo)[$f['campus']] ?? 'Campus') : 'All campuses',
        $f['year'] !== '' ? 'School year ' . $f['year'] : 'All school years', $f['dir'], $f['group'],
    ]));
}

/* ---------- Excel: a real .xlsx, one sheet for each table. Without PHP's zip extension it sends a CSV, which Excel also opens. ---------- */
function reportExcel(array $report, string $info, string $file): void
{
    while (ob_get_level() > 0) ob_end_clean();
    if (!class_exists('ZipArchive')) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $file . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $safe = static fn($v) => is_string($v) && preg_match('/^[=+\-@\t]/', $v) ? "'" . $v : $v;   // never run as a formula
        fputcsv($out, [$report['title'], $info]);
        foreach ($report['tables'] as [$heading, $columns, $rows]) {
            fputcsv($out, []); fputcsv($out, [$heading]); fputcsv($out, $columns);
            foreach ($rows as $row) fputcsv($out, array_map($safe, $row));
        }
        exit;
    }
    $x = static fn($v) => htmlspecialchars((string)preg_replace('/[^\P{C}\t\n\r]/u', '', (string)$v), ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    $letter = static function (int $n): string { $s = ''; for ($n++; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + ($n - 1) % 26) . $s; return $s; };
    $cell = static fn(int $c, int $r, $v, int $style) => is_int($v) || is_float($v)
        ? '<c r="' . $letter($c) . $r . '" s="' . $style . '"><v>' . $v . '</v></c>'
        : '<c r="' . $letter($c) . $r . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';

    $tmp = tempnam(sys_get_temp_dir(), 'xls');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $sheets = $rels = $types = '';
    foreach ($report['tables'] as $k => [$heading, $columns, $rows]) {
        $n = $k + 1;
        $body = '<row r="1" ht="24" customHeight="1">' . $cell(0, 1, $report['title'] . ': ' . $heading, 1) . '</row><row r="2">' . $cell(0, 2, $info . '. Made on ' . date('F j, Y'), 2) . '</row><row r="4" ht="22" customHeight="1">';
        $wide = [];
        foreach ($columns as $c => $name) { $body .= $cell($c, 4, $name, 3); $wide[$c] = mb_strlen($name); }
        $body .= '</row>';
        foreach ($rows as $r => $row) {
            $body .= '<row r="' . ($r + 5) . '">';
            foreach (array_values($row) as $c => $v) { $body .= $cell($c, $r + 5, $v, 4); $wide[$c] = max($wide[$c] ?? 0, min(48, mb_strlen((string)$v))); }
            $body .= '</row>';
        }
        $cols = '';
        foreach ($wide as $c => $w) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . ($w + 4) . '" customWidth="1"/>';
        $last = $letter(count($columns) - 1) . max(4, count($rows) + 4);
        $zip->addFromString("xl/worksheets/sheet$n.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"' . ($n === 1 ? ' tabSelected="1"' : '') . '><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>' . $cols . '</cols><sheetData>' . $body . '</sheetData><autoFilter ref="A4:' . $last . '"/></worksheet>');
        $sheets .= '<sheet name="' . $x(mb_substr($heading, 0, 31)) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rels   .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $types  .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $zip->addFromString('[Content_Types].xml', $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>');
    $zip->addFromString('_rels/.rels', $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', $head . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $line = '<left/><right/><top/><bottom style="thin"><color rgb="FFDCE1EA"/></bottom><diagonal/>';
    $zip->addFromString('xl/styles.xml', $head . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="15"/><color rgb="FF14254F"/><name val="Calibri"/></font><font><sz val="10"/><color rgb="FF566079"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2F529F"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>' . $line . '</border></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="5"><xf/><xf fontId="1" applyFont="1"/><xf fontId="2" applyFont="1"/><xf fontId="3" fillId="2" applyFont="1" applyFill="1"><alignment vertical="center"/></xf><xf borderId="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $zip->close();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}
