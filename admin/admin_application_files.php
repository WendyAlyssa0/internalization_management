<?php
/**
 * admin/admin_application_files.php: "see the documents first, then approve".
 *
 * An application can be approved only after the person who approves has opened every file that came
 * with it: the program requirements marked "with the application", and the passport copy if there is one.
 *   - admin/admin_open_file.php writes each opened file to the Audit Trail (adminFileSeen), so there is proof of who saw it.
 *   - A file that was sent again is a new file, so it must be opened again.
 *   - A required file that was not sent also stops the approval. The applicant can still send it on their Documents page.
 *   - "Not approve" is always possible.
 *
 * admin_application_files.php?id=12 answers with JSON; asset/js/admin/admin_applications.js asks for it after a file is opened.
 */
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/application_documents.php';
require_once __DIR__ . '/admin_role_helpers.php';

if (!function_exists('applicationFiles')) {

    /** Waiting longer than this many days shows in red */
    define('APPLICATION_SLOW_DAYS', 10);

    /** The reasons for "Not approve". The applicant sees the reason and the note. */
    define('APPLICATION_REASONS', ['Documents are not complete', 'Does not meet the requirements', 'No more slots', 'Other reason']);

    /** How many days ago */
    function applicationDays($created): int
    {
        $t = strtotime((string)$created);
        return $t ? max(0, (int)floor((strtotime('today') - strtotime(date('Y-m-d', $t))) / 86400)) : 0;
    }

    /** The applications that wait for a decision, the oldest first. $campusId > 0: only that campus. */
    function applicationQueue(PDO $pdo, int $campusId = 0): array
    {
        $st = $pdo->prepare("SELECT a.id, a.created_at, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name, p.program_name AS program
                             FROM applications a LEFT JOIN users u ON u.id = a.applicant_id LEFT JOIN programs p ON p.id = a.program_id
                             WHERE LOWER(TRIM(COALESCE(a.status, ''))) IN ('submitted', 'pending', 'under_review', '')" . ($campusId > 0 ? ' AND u.campus_id = ?' : '') . "
                             ORDER BY a.created_at, a.id");
        $st->execute($campusId > 0 ? [$campusId] : []);
        return array_map(static fn($r) => $r + ['days' => applicationDays($r['created_at'])], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The path of an applicant's file, or null when it is not a safe path inside uploads/ */
    function applicationFilePath($stored): ?string
    {
        $path = ltrim(str_replace('\\', '/', trim((string)$stored)), '/');
        return preg_match('~^uploads/(user_docs|passports)/~', $path) && !str_contains($path, '..') ? $path : null;
    }

    /** Saves "this person opened this file", once per person and file */
    function adminFileSeen(PDO $pdo, string $path): void
    {
        if (applicationFilePath($path) === null || adminFilesSeen($pdo, [$path])) return;
        adminLog($pdo, 'view_document', 'Opened file ' . $path);
    }

    /** Which of these files did this person open already? Returns [path => true] */
    function adminFilesSeen(PDO $pdo, array $paths): array
    {
        $texts = [];
        foreach ($paths as $path) $texts['Opened file ' . $path] = $path;
        if (!$texts) return [];
        try {
            $st = $pdo->prepare("SELECT DISTINCT description FROM audit_trail WHERE user_id = ? AND action = 'view_document' AND description IN ("
                . implode(',', array_fill(0, count($texts), '?')) . ')');
            $st->execute(array_merge([(int)($_SESSION['user_id'] ?? 0)], array_keys($texts)));
            $seen = [];
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $text) if (isset($texts[$text])) $seen[$texts[$text]] = true;
            return $seen;
        } catch (Throwable $e) {
            error_log('files seen: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * The files of one application.
     * Returns ['files' => [[name, note, href, state], ...], 'left' => how many stop the approval, 'why' => text for the page].
     * state: seen, open (not opened yet), missing (required, not sent), lost (required, but the file is not on the server), gone (the same, not required), none (optional, not sent)
     */
    function applicationFiles(PDO $pdo, int $appId): array
    {
        $st = $pdo->prepare('SELECT a.applicant_id, a.program_id, COALESCE(NULLIF(TRIM(a.participant_type), \'\'), u.account_type) AS type
                             FROM applications a LEFT JOIN users u ON u.id = a.applicant_id WHERE a.id = ?');
        $st->execute([$appId]);
        $app = $st->fetch(PDO::FETCH_ASSOC);
        if (!$app) return ['files' => [], 'left' => 1, 'why' => 'Application not found.'];

        $files = [];   // [name, path or null, required]
        $used  = [];
        foreach (applicationChecklist($pdo, (int)$app['applicant_id'], $appId, (int)$app['program_id'], (string)$app['type'], false) as $r) {
            if (!empty($r['doc_id'])) $used[(int)$r['doc_id']] = true;
            if (empty($r['submit_with_application'])) continue;   // these are sent after the approval
            $files[] = [(string)$r['requirement_name'], empty($r['uploaded_file']) ? null : (string)$r['uploaded_file'], !empty($r['is_required'])];
        }
        /* Sent for a requirement that was changed or removed from the program later */
        $st = $pdo->prepare('SELECT id, file_path FROM user_documents WHERE application_id = ? AND file_path <> \'\'');
        $st->execute([$appId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($used[(int)$r['id']])) $files[] = ['Other file', (string)$r['file_path'], false];
        }
        try {
            $st = $pdo->prepare('SELECT file_path FROM applicant_passports WHERE user_id = ?');
            $st->execute([(int)$app['applicant_id']]);
            if ($passport = (string)$st->fetchColumn()) $files[] = ['Passport copy', $passport, false];
        } catch (Throwable $e) {
            error_log('application files, passport: ' . $e->getMessage());   // table not created yet
        }

        $seen  = adminFilesSeen($pdo, array_values(array_filter(array_map(static fn($f) => applicationFilePath($f[1]), $files))));
        $count = ['open' => 0, 'missing' => 0, 'lost' => 0];
        $out   = [];
        foreach ($files as [$name, $stored, $required]) {
            $path  = applicationFilePath($stored);
            $state = $stored === null ? ($required ? 'missing' : 'none')
                   : ($path === null || !is_file(dirname(__DIR__) . '/' . $path) ? 'lost' : (isset($seen[$path]) ? 'seen' : 'open'));
            if ($state === 'lost' && !$required) $state = 'gone';   // optional or from a removed requirement: shown, but it does not stop the approval
            if (isset($count[$state])) $count[$state]++;
            $out[] = [
                'name'  => $name,
                'type'  => strtolower(pathinfo((string)$path, PATHINFO_EXTENSION)),
                'state' => $state,
                'note'  => ['seen' => 'Opened', 'open' => 'Not opened yet', 'missing' => 'Not sent yet', 'lost' => 'File is missing', 'gone' => 'File is missing (not required)', 'none' => 'Optional, not sent'][$state],
                'href'  => in_array($state, ['seen', 'open'], true) ? 'admin_open_file.php?path=' . rawurlencode($path) : null,
            ];
        }

        $why = [];
        if ($count['open'])    $why[] = 'Open ' . ($count['open'] === 1 ? '1 more document' : $count['open'] . ' documents') . ' first.';
        if ($count['missing']) $why[] = ($count['missing'] === 1 ? '1 required document is' : $count['missing'] . ' required documents are') . ' not sent yet.';
        if ($count['lost'])    $why[] = ($count['lost'] === 1 ? '1 file is' : $count['lost'] . ' files are') . ' missing. Ask the applicant to send it again.';
        return ['files' => $out, 'left' => array_sum($count), 'why' => implode(' ', $why)];
    }
}

/* Opened as its own address, not from another page */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (!(canManageActivities() || isApprover() || isAdmin())) {
        http_response_code(403);
        exit(json_encode(['success' => false, 'message' => 'Forbidden']));
    }
    $id = (int)($_GET['id'] ?? 0);
    adminCampusStop(db(), 'applications', $id);
    exit(json_encode(['success' => true] + applicationFiles(db(), $id), JSON_INVALID_UTF8_SUBSTITUTE));
}
