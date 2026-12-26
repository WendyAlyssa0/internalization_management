<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('adminCurrentRole')) {
    function adminCurrentRole(): string
    {
        $role = strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? '')));
        return str_replace('_', ' ', $role);
    }
}

if (!function_exists('isSuperAdmin')) {
    function isSuperAdmin(): bool
    {
        return in_array(adminCurrentRole(), ['super admin', 'sa'], true);
    }
}

if (!function_exists('isAdmin')) {
    function isAdmin(): bool
    {
        return in_array(adminCurrentRole(), ['admin', 'ad'], true);
    }
}

if (!function_exists('isApprover')) {
    function isApprover(): bool
    {
        return in_array(adminCurrentRole(), ['approving official', 'bor secretary'], true);
    }
}

if (!function_exists('canManageSystem')) {
    function canManageSystem(): bool
    {
        return isAdmin() || isSuperAdmin();
    }
}

if (!function_exists('canManagePrograms')) {
    function canManagePrograms(): bool
    {
        return canManageSystem() || in_array(adminCurrentRole(), ['campus coordinator', 'ovplia staff'], true);
    }
}

if (!function_exists('canManagePartners')) {
    function canManagePartners(): bool
    {
        return canManagePrograms();
    }
}

if (!function_exists('canManageActivities')) {
    function canManageActivities(): bool
    {
        return canManagePrograms();
    }
}

if (!function_exists('canManageAnnouncements')) {
    function canManageAnnouncements(): bool
    {
        return canManagePrograms();
    }
}

/* =====================================================================
   ADMIN vs SUPER ADMIN
   Super Admin: full control (accounts of staff, settings, audit trail, final decisions).
   Admin:       the daily work (programs, partners, documents, mobility, website, applicants).
   To change who may do something, change it here. The menu, the pages and the save
   requests all use these functions.
===================================================================== */

/* Create, edit or delete staff accounts and choose a person's role */
if (!function_exists('canManageStaffAccounts')) {
    function canManageStaffAccounts(): bool
    {
        return isSuperAdmin();
    }
}

/* May this user edit the account of someone with $targetRole? An admin may also edit their own. */
if (!function_exists('canManageAccount')) {
    function canManageAccount(string $targetRole, bool $isSelf = false): bool
    {
        $targetRole = str_replace('_', ' ', strtolower(trim($targetRole)));
        return canManageStaffAccounts() || $targetRole === 'applicant' || ($isSelf && isAdmin());
    }
}

/* Reports page and its files */
if (!function_exists('canDownloadReports')) {
    function canDownloadReports(): bool
    {
        return canManageActivities() || isAdmin();
    }
}

/* Settings page */
if (!function_exists('canManageSettings')) {
    function canManageSettings(): bool
    {
        return isSuperAdmin();
    }
}

/* Audit Trail page */
if (!function_exists('canViewAuditTrail')) {
    function canViewAuditTrail(): bool
    {
        return isSuperAdmin();
    }
}

/* Final approve / reject of an application (approving officials too).
   To let a Campus Coordinator decide for their own campus too, use:
   return isApprover() || isSuperAdmin() || adminCurrentRole() === 'campus coordinator'; */
if (!function_exists('canDecideApplications')) {
    function canDecideApplications(): bool
    {
        return isApprover() || isSuperAdmin();
    }
}

/* Permanently delete an application */
if (!function_exists('canDeleteApplications')) {
    function canDeleteApplications(): bool
    {
        return isSuperAdmin();
    }
}

/* Dashboard pages only a Super Admin may open: page => name */
if (!function_exists('superAdminPages')) {
    function superAdminPages(): array
    {
        return array_filter([
            'settings'    => canManageSettings() ? '' : 'Settings',
            'audit_trail' => canViewAuditTrail() ? '' : 'Audit Trail',
        ]);
    }
}

/* "Who can do what" list on the User Accounts page: [task, Admin, Super Admin] */
if (!function_exists('adminRoleGuide')) {
    function adminRoleGuide(): array
    {
        return [
            ['Programs, partners and requirements', true, true],
            ['Check documents and requirements', true, true],
            ['Mobility, travel and post-program', true, true],
            ['Announcements and website content', true, true],
            ['Applicant accounts', true, true],
            ['Approve or reject applications', false, true],
            ['Delete applications', false, true],
            ['Staff accounts and roles', false, true],
            ['Settings', false, true],
            ['Audit trail', false, true],
        ];
    }
}

/* =====================================================================
   CAMPUS LIMIT
   A Campus Coordinator works only with their own campus. The campus is read from the
   database by admin_staff_guard.php every time a page opens, so a change on the User Accounts
   page works at once. All other staff see every campus.
   Every list and every save uses these functions.
===================================================================== */

/* The campus this user is limited to; 0 = all campuses */
if (!function_exists('adminCampusId')) {
    function adminCampusId(): int
    {
        return adminCurrentRole() === 'campus coordinator' ? (int)($_SESSION['campus_id'] ?? 0) : 0;
    }

    /* SQL: only the people of this campus. $userColumn = the column with the user's id */
    function adminCampusSql(string $userColumn, int $campusId = -1): string
    {
        $campusId = $campusId < 0 ? adminCampusId() : $campusId;
        return $campusId > 0 ? " AND $userColumn IN (SELECT id FROM users WHERE campus_id = $campusId)" : '';
    }

    /* The campus numbers of a program as plain text: [8, "10"] -> ,8,10, */
    function adminProgramCampusText(string $alias = 'p'): string
    {
        return "CONCAT(',', REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($alias.eligible_campuses, ''), '[', ''), ']', ''), '\"', ''), ' ', ''), ',')";
    }

    /* SQL: programs open to this campus (a program with no campus chosen is open to all) */
    function adminProgramSql(string $alias = 'p', int $campusId = -1): string
    {
        $campusId = $campusId < 0 ? adminCampusId() : $campusId;
        $text = adminProgramCampusText($alias);
        return $campusId > 0 ? " AND ($text = ',,' OR $text LIKE '%,$campusId,%')" : '';
    }

    /* SQL: inbound participants of this campus: their program is only for this campus or includes it,
       or this coordinator added them. (An inbound participant has no campus of their own.) */
    function adminInboundSql(string $alias = 'i', int $campusId = -1): string
    {
        $own = $campusId < 0;
        $campusId = $own ? adminCampusId() : $campusId;
        if ($campusId <= 0) return '';
        $me = $own ? " OR $alias.created_by = " . (int)($_SESSION['user_id'] ?? 0) : '';
        return " AND ($alias.program_id IN (SELECT ip.id FROM programs ip WHERE " . adminProgramCampusText('ip') . " LIKE '%,$campusId,%')$me)";
    }

    /* May this user work on one record? $kind = the table (or 'program' to change a program) */
    function adminCampusOwns(PDO $pdo, string $kind, int $id): bool
    {
        $campusId = adminCampusId();
        if ($campusId <= 0) return true;
        $people = adminCampusSql('x.user_id');
        $sql = [
            'users'                    => 'SELECT 1 FROM users x WHERE x.id = ?' . adminCampusSql('x.id'),
            'applications'             => 'SELECT 1 FROM applications x WHERE x.id = ?' . adminCampusSql('x.applicant_id'),
            'travel_information'       => 'SELECT 1 FROM travel_information x WHERE x.id = ?' . $people,
            'user_documents'           => 'SELECT 1 FROM user_documents x WHERE x.id = ?' . $people,
            'documents'                => 'SELECT 1 FROM documents x WHERE x.id = ?' . $people,
            'applicant_passports'      => 'SELECT 1 FROM applicant_passports x WHERE x.id = ?' . $people,
            'post_program_submissions' => 'SELECT 1 FROM post_program_submissions x WHERE x.id = ? AND ((1 = 1' . $people . ')'
                                        . ' OR x.inbound_id IN (SELECT i.id FROM inbound_participants i WHERE 1 = 1' . adminInboundSql() . '))',
            'activity_monitoring'      => 'SELECT 1 FROM activity_monitoring x WHERE x.id = ? AND (x.student_id IN (SELECT id FROM users WHERE campus_id = ' . $campusId . ')'
                                        . ' OR x.student_id IN (SELECT i.user_id FROM inbound_participants i WHERE i.user_id IS NOT NULL' . adminInboundSql() . '))',
            'inbound_participants'     => 'SELECT 1 FROM inbound_participants i WHERE i.id = ?' . adminInboundSql(),
            /* a program for several campuses belongs to the office; the coordinator changes only their campus's own */
            'program'                  => 'SELECT 1 FROM programs x WHERE x.id = ? AND ' . adminProgramCampusText('x') . " = ',$campusId,'",
        ][$kind] ?? '';
        if ($sql === '') return false;
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$id]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            error_log('campus check ' . $kind . ': ' . $e->getMessage());
            return false;
        }
    }

    /* Stops a save request about another campus. The answer has every key the page scripts look for. */
    function adminCampusStop(PDO $pdo, string $kind, int $id): void
    {
        if (adminCampusOwns($pdo, $kind, $id)) return;
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(403);
        header('Content-Type: application/json');
        $text = $kind === 'program' ? 'You can change only the programs of your own campus.' : 'This record belongs to another campus.';
        echo json_encode(['success' => false, 'ok' => false, 'message' => $text, 'error' => $text]);
        exit;
    }

    /* Writes "who did what" to the Audit Trail. A problem here never stops the work. */
    function adminLog(PDO $pdo, string $action, string $description): void
    {
        try {
            $pdo->prepare('INSERT INTO audit_trail (user_id, action, description, created_at) VALUES (?, ?, ?, NOW())')
                ->execute([(int)($_SESSION['user_id'] ?? 0), $action, $description]);
        } catch (Throwable $e) {
            error_log('audit: ' . $e->getMessage());
        }
    }
}

/* The label of an application status in the admin tables: [text, colour class of .u-tag] */
if (!function_exists('adminAppStatus')) {
    function adminAppStatus($status): array
    {
        $key = strtolower(str_replace(' ', '_', trim((string)$status)));
        return [
            ''             => ['New', 'is-new'],
            'submitted'    => ['New', 'is-new'],
            'pending'      => ['New', 'is-new'],
            'under_review' => ['In review', 'is-rev'],
            'approved'     => ['Approved', 'is-ok'],
            'traveling'    => ['Traveling', 'is-go'],
            'completed'    => ['Completed', 'is-done'],
            'rejected'     => ['Not approved', 'is-bad'],
            'declined'     => ['Not approved', 'is-bad'],
            'cancelled'    => ['Cancelled', 'is-cancel'],
        ][$key] ?? [ucfirst(str_replace('_', ' ', $key)), ''];
    }
}

/* First letters of a name, for the round picture in a table */
if (!function_exists('adminInitials')) {
    function adminInitials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        $first = array_map(static fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice($words, 0, 2));
        return implode('', $first) ?: '?';
    }
}

/* The blue banner on top of an admin page. $title = [white words, yellow words] */
if (!function_exists('adminBanner')) {
    require_once __DIR__ . '/../config/trip_ui.php';
    /* The title and the small text of every admin page. Change the words here. */
    function adminPageWords(array $title, string $text): array
    {
        $words = [
            'programs'             => ['Program Management', 'Manage international programs, eligibility, and application windows.'],
            'applications'         => ['Applications Management', 'Handles all submitted mobility applications.'],
            'partners'             => ['Partner Institution Management', 'Manage international partners, MOA/MOU agreements, and contacts.'],
            'agreement_types'      => ['Agreement Type Management', 'Define and manage agreement types used across partner contracts.'],
            'program_category'     => ['Program Category Management', 'Manage program categories used in mobility and internationalization programs.'],
            'degree_programs'      => ['Degree Program Lists', 'Maintain the degree programs of each campus used for eligibility and applicant accounts.'],
            'countries_addresses'  => ['Country & Address Management', 'Manage partner countries and their associated addresses.'],
            'documents'            => ['Document Management', 'Handles all uploaded documents, including applicant requirement uploads.'],
            'program_requirements' => ['Program Requirements', 'Assign the documents that applicants submit for each program.'],
            'travel_requirements'  => ['Travel Requirements', 'Assign the documents that approved applicants submit before they travel.'],
            'inbound_students'     => ['Inbound Participants', 'Record visiting students, faculty, and non-teaching staff.'],
            'outbound_students'    => ['Outbound Participants', 'Review submitted outbound mobility applications.'],
            'student_management'   => ['Applicant Directory', 'Manage approved mobility applicants and records.'],
            'approved_students'    => ['Approved Applicants', 'Every applicant approved in Applications Management appears here.'],
            'travel_information'   => ['Travel Information', 'Manage flight details and travel statuses of approved applicants.'],
            'activity_reports'     => ['Activity Reports', 'Weekly reports, and the final reports after the program.'],
            'notifications'        => ['Notifications', 'System-wide alerts and updates.'],
            'announcements'        => ['Announcement Management', 'Create and manage announcements for students and partner institutions.'],
            'forms'                => ['Form Management', 'Forms that applicants download or fill in online.'],
            'users'                => ['User Management', 'Manage system accounts, coordinator assignments, and applicant types.'],
            'office_role'          => ['Office & Roles', 'What the office does, how to reach it and who works there.'],
            'website_content'      => ['Photos & History', 'Activity photos and the history timeline of the public website.'],
            'site_content'         => ['Texts & Options', 'Change the words and choices of the website and the applicant portal.'],
            'settings'             => ['General Settings', 'Configure system-wide settings for the Internationalization Management System.'],
            'reports'              => ['Reports', 'Choose a report to see it here, then download the file.'],
            'audit_trail'          => ['Audit Trail', 'System activity records and user tracking.'],
        ][(string)($_GET['page'] ?? 'home')] ?? null;
        return $words ? [[$words[0]], $words[1]] : [$title, $text];
    }
    function adminBanner(string $tag, array $title, string $text): string
    {
        [$title, $text] = adminPageWords($title, $text);
        return '<div class="tp a-top">' . tripBanner(['small' => true, 'tag' => $tag, 'title' => $title, 'text' => $text]) . '</div>';
    }
    /* The banner of the new pages. $side = a button or a box on the right, $below = the row under the text (both are HTML) */
    function adminHead(array $title, string $text, string $side = '', string $below = ''): string
    {
        [$title, $text] = adminPageWords($title, $text);
        return '<header class="u-ban k-ban' . ($side !== '' ? ' has-side' : '') . '"><canvas id="globeBg" data-place="trip" aria-hidden="true"></canvas><div class="u-ban-in">'
             . '<div class="k-head"><div><h2>' . tripE($title[0]) . ' <em>' . tripE($title[1] ?? '') . '</em>' . tripE($title[2] ?? '') . '</h2><p>' . tripE($text) . '</p></div>' . $side . '</div>'
             . $below . '</div></header>';
    }
    /* 1 program, 2 programs */
    function adminCount($n, string $one, string $many = ''): string
    {
        return number_format((int)$n) . ' ' . ((int)$n === 1 ? $one : ($many !== '' ? $many : $one . 's'));
    }
}
