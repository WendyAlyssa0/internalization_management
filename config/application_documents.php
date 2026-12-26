<?php
/**
 * Requirements and document uploads (applicant side).
 *
 *  - The checklist is per application: the requirements of that application's
 *    program for the applicant's participant type (student / faculty / non-teaching).
 *  - Every uploaded file is saved against one application (user_documents.application_id).
 *  - Uploads are PDF only.
 *  - Initial application materials (submit_with_application = 1) can be uploaded or
 *    replaced while the application is pending; the rest open after approval.
 *  - The passport (applicant_passports) belongs to the person and is shown on
 *    every application's checklist.
 *
 * Used by user/user_documents.php, user/user_apply.php, user/user_home.php, user/user_my_applications.php,
 * user/user_my_application_detail.php and user/user_travel_information.php.
 */
require_once __DIR__ . '/program_info.php';
require_once __DIR__ . '/application_workflow.php';

if (!function_exists('appDocTypeSql')) {

    define('APPDOC_MAX_BYTES', 5 * 1024 * 1024);

    /**
     * Columns of program_requirements, read once. Several were added by migrations
     * (applicant_type, submit_with_application, template_path, requirement_file, form_id);
     * on a database where one is missing the pages fall back instead of failing.
     * Run database/migrations/migration_requirements_catchup.sql to add them all.
     */
    function appDocPrColumns(): array {
        static $cols = null;
        if ($cols === null) {
            $cols = [];
            try {
                if (function_exists('db')) {
                    foreach (db()->query("SHOW COLUMNS FROM program_requirements")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $cols[strtolower((string)$c['Field'])] = true;
                    }
                }
            } catch (Throwable $e) {
                error_log('appDocPrColumns: ' . $e->getMessage());
            }
            if (!$cols) {
                // Could not inspect the table: assume the current schema.
                foreach (['applicant_type', 'submit_with_application', 'template_path', 'requirement_file', 'form_id'] as $c) $cols[$c] = true;
            }
        }
        return $cols;
    }

    /** "{$alias}.{$col}" when the column exists, otherwise the SQL fallback (e.g. '0'). */
    function prCol(string $alias, string $col, string $fallback = 'NULL'): string {
        return isset(appDocPrColumns()[$col]) ? "{$alias}.{$col}" : $fallback;
    }

    /** 'student' | 'faculty' | 'non-teaching' (anything else counts as student). */
    function appDocTypeKey(string $typeKey): string {
        $k = strtolower(trim($typeKey));
        return in_array($k, ['student', 'faculty', 'non-teaching'], true) ? $k : 'student';
    }

    /**
     * SQL condition: the program requirement (alias $alias) applies to this participant type.
     * The type key is whitelisted, so it is safe to inline (keeps placeholder order simple
     * inside correlated sub-queries).
     */
    function appDocTypeSql(string $alias, string $typeKey): string {
        $k = appDocTypeKey($typeKey);
        if (!isset(appDocPrColumns()['applicant_type'])) return '1=1'; // no per-type requirements yet
        return "({$alias}.applicant_type IS NULL OR {$alias}.applicant_type = '' OR LOWER({$alias}.applicant_type) = '{$k}')";
    }

    /**
     * Validates one uploaded file as a PDF of at most 5 MB.
     * Returns an error message, or null when the file is acceptable.
     */
    function appDocPdfError(int $error, string $tmp, int $size): ?string {
        if ($error === UPLOAD_ERR_NO_FILE) return 'Please choose a PDF file.';
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) return 'The file is larger than 5 MB.';
        if ($error !== UPLOAD_ERR_OK) return 'The upload failed. Please try again.';
        if ($size <= 0 || $size > APPDOC_MAX_BYTES) return 'The file must be a PDF of up to 5 MB.';
        if (!is_uploaded_file($tmp)) return 'Invalid upload.';

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $fh   = @fopen($tmp, 'rb');
        $head = $fh ? (string)fread($fh, 5) : '';
        if ($fh) fclose($fh);
        if ($mime !== 'application/pdf' || $head !== '%PDF-') {
            return 'Only PDF files are accepted. Please save or scan the document as a PDF.';
        }
        return null;
    }

    /** Moves a validated PDF into uploads/user_docs/. Returns the relative path; throws on failure. */
    function appDocStorePdf(string $tmp): string {
        $dir = __DIR__ . '/../uploads/user_docs/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Upload folder unavailable: ' . $dir);
        }
        $name = bin2hex(random_bytes(16)) . '.pdf';
        if (!move_uploaded_file($tmp, $dir . $name)) {
            throw new RuntimeException('Could not move the uploaded file.');
        }
        return 'uploads/user_docs/' . $name;
    }

    /** Deletes a stored upload, only inside uploads/user_docs/. */
    function appDocDeleteFile(?string $relative): void {
        if (!is_string($relative) || !str_starts_with($relative, 'uploads/user_docs/') || str_contains($relative, '..')) return;
        $full = __DIR__ . '/../' . $relative;
        if (is_file($full) && !@unlink($full)) error_log('Could not delete old upload: ' . $full);
    }

    /**
     * Requirement name / description for alias $pr (program_requirements) and $r (requirements).
     * A name typed on the program requirement wins; the Requirements library is the fallback.
     * Used with LEFT JOIN requirements, so a requirement without a library row is still listed.
     */
    function appDocReqNameSql(string $pr = 'pr', string $r = 'r'): string {
        $parts = [];
        foreach (['requirement_name', 'requirement_title', 'title'] as $c) {
            if (isset(appDocPrColumns()[$c])) $parts[] = "NULLIF(TRIM({$pr}.{$c}), '')";
        }
        $parts[] = "NULLIF(TRIM({$r}.requirement_name), '')";
        return 'COALESCE(' . implode(', ', $parts) . ", 'Requirement')";
    }
    function appDocReqDescSql(string $pr = 'pr', string $r = 'r'): string {
        $own = isset(appDocPrColumns()['description']) ? "NULLIF(TRIM({$pr}.description), ''), " : '';
        return "COALESCE({$own}{$r}.description, '')";
    }

    /** Columns of the forms table, read once (form_type / form_schema were added by a migration). */
    function appDocFormsColumns(PDO $pdo): array {
        static $cols = null;
        if ($cols === null) {
            $cols = [];
            try {
                foreach ($pdo->query("SHOW COLUMNS FROM forms")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                    $cols[strtolower((string)$c['Field'])] = true;
                }
            } catch (Throwable $e) {
                error_log('appDocFormsColumns: ' . $e->getMessage());
            }
        }
        return $cols;
    }

    /** True when program_requirements.form_id exists (database/migrations/migration_add_requirement_form_link.sql). */
    function appDocFormLinkReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = (bool)$pdo->query("SHOW COLUMNS FROM program_requirements LIKE 'form_id'")->fetchColumn();
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /**
     * SQL pieces for a requirement's template: its own template file first, then the
     * file of the linked downloadable form from the Forms library.
     * Returns [select columns, LEFT JOIN] for the program_requirements alias $alias.
     */
    function appDocTemplateSql(PDO $pdo, string $alias = 'pr'): array {
        $parts = [];
        foreach (['template_path', 'requirement_file'] as $c) {
            if (isset(appDocPrColumns()[$c])) $parts[] = "NULLIF({$alias}.{$c}, '')";
        }
        $own = $parts ? implode(', ', $parts) : 'NULL';
        if (!appDocFormLinkReady($pdo)) {
            return ["COALESCE($own, NULL) AS template_file, NULL AS form_id, NULL AS form_name", ''];
        }
        /* A form chosen as a requirement's template stays usable even when it is hidden from the
           general forms list (Inactive): before, switching a form off made the template vanish
           from the requirement. The form_type check is only used when that column exists. */
        $typeCheck = isset(appDocFormsColumns($pdo)['form_type']) ? " AND (lf.form_type IS NULL OR lf.form_type <> 'online')" : '';
        return [
            "COALESCE($own, lf.file_path) AS template_file, lf.id AS form_id, lf.form_name AS form_name",
            "LEFT JOIN forms lf ON lf.id = {$alias}.form_id AND lf.file_path LIKE 'uploads/forms/%'{$typeCheck}",
        ];
    }

    /** user_documents.requirement_source exists (program vs travel uploads). */
    function appDocUdSourceReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try { $ready = (bool)$pdo->query("SHOW COLUMNS FROM user_documents LIKE 'requirement_source'")->fetchColumn(); }
            catch (Throwable $e) { $ready = false; }
        }
        return $ready;
    }

    /** Travel requirements can be shown and uploaded (table + source column exist). */
    function appDocTravelReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try { $ready = appDocUdSourceReady($pdo) && (bool)$pdo->query("SHOW TABLES LIKE 'travel_requirements'")->fetchColumn(); }
            catch (Throwable $e) { $ready = false; }
        }
        return $ready;
    }

    /** Template columns + join for travel_requirements (alias $a): its own file, else the linked form. */
    function appDocTravelTemplateSql(PDO $pdo, string $a = 't'): array {
        $typeCheck = isset(appDocFormsColumns($pdo)['form_type']) ? " AND (lf.form_type IS NULL OR lf.form_type <> 'online')" : '';
        return [
            "COALESCE(NULLIF({$a}.template_path, ''), lf.file_path) AS template_file, lf.id AS form_id, lf.form_name AS form_name",
            "LEFT JOIN forms lf ON lf.id = {$a}.form_id AND lf.file_path LIKE 'uploads/forms/%'{$typeCheck}",
        ];
    }

    /**
     * Checklist ids: positive = program_requirements.id, negative = travel_requirements.id.
     * Returns [the real requirement_id, SQL condition on user_documents (alias-free)].
     */
    function appDocUploadKey(PDO $pdo, int $checklistId): array {
        if ($checklistId < 0) {
            return [-$checklistId, appDocUdSourceReady($pdo) ? " AND requirement_source = 'travel'" : ' AND 1 = 0'];
        }
        return [$checklistId, appDocUdSourceReady($pdo) ? " AND COALESCE(requirement_source, 'program') = 'program'" : ''];
    }

    /** Template of a travel requirement of one of the applicant's own approved applications: [path, name] or null. */
    function appDocTravelTemplate(PDO $pdo, int $travelId, int $userId, int $appId): ?array {
        if (!appDocTravelReady($pdo)) return null;
        [$tCols, $tJoin] = appDocTravelTemplateSql($pdo, 't');
        $st = $pdo->prepare("
            SELECT $tCols, COALESCE(r.requirement_name, 'Template') AS requirement_name
            FROM travel_requirements t
            LEFT JOIN requirements r ON r.id = t.requirement_id
            INNER JOIN applications a ON a.program_id = t.program_id
            $tJoin
            WHERE t.id = ? AND a.applicant_id = ? AND (? = 0 OR a.id = ?)
              AND LOWER(TRIM(COALESCE(a.status, ''))) IN ('approved', 'traveling', 'completed')
            LIMIT 1
        ");
        $st->execute([$travelId, $userId, $appId, $appId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row && !empty($row['template_file']) ? [$row['template_file'], $row['requirement_name']] : null;
    }

    /**
     * The checklist of one application: every requirement of its program for this
     * participant type, with the file uploaded for THIS application (or an older
     * row saved before uploads were tied to an application).
     * Each row gets 'state': missing | pending | approved | rejected.
     */
    function applicationChecklist(PDO $pdo, int $userId, int $appId, int $programId, string $typeKey, bool $withTravel = true): array {
        [$tplCols, $tplJoin] = appDocTemplateSql($pdo, 'pr');
        $udSrc = appDocUdSourceReady($pdo);
        $progOnly = $udSrc ? " AND COALESCE(ud2.requirement_source, 'program') = 'program'" : '';
        $withApp = prCol('pr', 'submit_with_application', '0');
        static $hasRemark = null;
        $hasRemark ??= (bool)$pdo->query("SHOW COLUMNS FROM user_documents LIKE 'remark'")->fetchColumn();
        $remarkCol = $hasRemark ? 'ud.remark' : 'NULL';
        $st = $pdo->prepare("
            SELECT pr.id, pr.is_required, $withApp AS submit_with_application,
                   $tplCols,
                   " . appDocReqNameSql('pr', 'r') . " AS requirement_name,
                   " . appDocReqDescSql('pr', 'r') . " AS description,
                   ud.id AS doc_id, ud.file_path AS uploaded_file, ud.uploaded_at,
                   COALESCE(ud.status, 'pending') AS review_status, $remarkCol AS remark,
                   'program' AS source
            FROM program_requirements pr
            /* LEFT JOIN: a requirement with no row in the Requirements library is still listed
               (INNER JOIN hid it from every applicant page) */
            LEFT JOIN requirements r ON r.id = pr.requirement_id
            $tplJoin
            LEFT JOIN user_documents ud ON ud.id = (
                SELECT ud2.id FROM user_documents ud2
                WHERE ud2.user_id = ? AND ud2.requirement_id = pr.id{$progOnly}
                  AND (ud2.application_id = ? OR ud2.application_id IS NULL)
                ORDER BY (ud2.application_id IS NULL) ASC, ud2.uploaded_at DESC
                LIMIT 1
            )
            WHERE pr.program_id = ? AND " . appDocTypeSql('pr', $typeKey) . "
            ORDER BY submit_with_application DESC, pr.is_required DESC, requirement_name ASC
        ");
        $st->execute([$userId, $appId, $programId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        /* Travel requirements (admin > Travel Requirements): only for an application that passed
           approval. Their id is negative (-travel_requirements.id) so they never clash with a program
           requirement of the same number; uploads are saved with requirement_source = 'travel'. */
        if ($withTravel && appDocTravelReady($pdo)) {
            $stA = $pdo->prepare("SELECT status FROM applications WHERE id = ? AND applicant_id = ?");
            $stA->execute([$appId, $userId]);
            if (wfPassedApproval($stA->fetchColumn() ?: '')) {
                $k = appDocTypeKey($typeKey);
                [$tCols, $tJoin] = appDocTravelTemplateSql($pdo, 't');
                $st = $pdo->prepare("
                    SELECT -t.id AS id, t.is_required, 0 AS submit_with_application,
                           $tCols,
                           COALESCE(r.requirement_name, 'Travel requirement') AS requirement_name,
                           r.description AS description,
                           ud.id AS doc_id, ud.file_path AS uploaded_file, ud.uploaded_at,
                           COALESCE(ud.status, 'pending') AS review_status, $remarkCol AS remark,
                           'travel' AS source
                    FROM travel_requirements t
                    LEFT JOIN requirements r ON r.id = t.requirement_id
                    $tJoin
                    LEFT JOIN user_documents ud ON ud.id = (
                        SELECT ud2.id FROM user_documents ud2
                        WHERE ud2.user_id = ? AND ud2.requirement_id = t.id AND ud2.requirement_source = 'travel'
                          AND (ud2.application_id = ? OR ud2.application_id IS NULL)
                        ORDER BY (ud2.application_id IS NULL) ASC, ud2.uploaded_at DESC
                        LIMIT 1
                    )
                    WHERE t.program_id = ?
                      AND (t.applicant_type IS NULL OR t.applicant_type = '' OR LOWER(t.applicant_type) = '{$k}')
                    ORDER BY t.is_required DESC, requirement_name ASC
                ");
                $st->execute([$userId, $appId, $programId]);
                $rows = array_merge($rows, $st->fetchAll(PDO::FETCH_ASSOC));
            }
        }

        foreach ($rows as &$row) {
            $row['state'] = empty($row['uploaded_file']) ? 'missing' : strtolower((string)$row['review_status']);
            if (!in_array($row['state'], ['missing', 'pending', 'approved', 'rejected'], true)) $row['state'] = 'pending';
        }
        unset($row);
        return $rows;
    }

    /** Whether the applicant may upload/replace this requirement now. */
    function checklistCanUpload(array $row, string $appStatus): bool {
        if ($row['state'] === 'approved') return false;
        $s = wfNormalize($appStatus);
        if (!empty($row['submit_with_application'])) {
            return in_array($s, ['submitted', 'under_review', 'approved'], true);
        }
        return $s === 'approved';
    }

    /**
     * What the applicant sees for one form/requirement: [key, label, icon].
     *   approved   Approved
     *   submitted  Submitted · pending review
     *   attention  Needs attention (rejected, or required and still missing while it can be uploaded)
     *   missing    Not submitted (optional, or not open yet)
     * The key doubles as the CSS chip class.
     */
    function checklistStatus(array $row, string $appStatus): array {
        $open = checklistCanUpload($row, $appStatus);
        return match ($row['state']) {
            'approved' => ['approved',  'Approved', 'fa-circle-check'],
            'pending'  => ['submitted', 'Submitted · pending review', 'fa-clock'],
            'rejected' => ['attention', 'Incomplete – please comply', 'fa-triangle-exclamation'],
            default    => !$open
                ? ['missing', wfPassedApproval($appStatus) ? 'Not submitted · uploads closed' : 'Not submitted · opens after approval', 'fa-lock']
                : (!empty($row['is_required'])
                    ? ['attention', 'Please upload this', 'fa-circle-exclamation']
                    : ['missing', 'Not submitted (optional)', 'fa-circle']),
        };
    }

    /**
     * Counts for the checklist (required items only):
     *   total, done (uploaded and not rejected), approved, pending,
     *   missing (names not uploaded), rejected (names to upload again).
     */
    function checklistSummary(array $rows): array {
        $out = ['total' => 0, 'done' => 0, 'approved' => 0, 'pending' => 0, 'missing' => [], 'rejected' => []];
        foreach ($rows as $r) {
            if (empty($r['is_required'])) continue;
            $out['total']++;
            switch ($r['state']) {
                case 'approved': $out['done']++; $out['approved']++; break;
                case 'pending':  $out['done']++; $out['pending']++;  break;
                case 'rejected': $out['rejected'][] = (string)$r['requirement_name']; break;
                default:         $out['missing'][]  = (string)$r['requirement_name'];
            }
        }
        return $out;
    }

    /** Recomputes applications.documents_status for one application. */
    function refreshApplicationDocumentsStatus(PDO $pdo, int $appId, int $userId, int $programId, string $typeKey): void {
        $sum = checklistSummary(applicationChecklist($pdo, $userId, $appId, $programId, $typeKey, false));
        $status = $sum['total'] > 0 && $sum['done'] >= $sum['total'] ? 'complete' : 'incomplete';
        $pdo->prepare("UPDATE applications SET documents_status = ? WHERE id = ? AND applicant_id = ?")
            ->execute([$status, $appId, $userId]);
    }

    /** True when the applicant_passports table exists (migration has been run). */
    function passportTableReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = (bool)$pdo->query("SHOW TABLES LIKE 'applicant_passports'")->fetchColumn();
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** The applicant's passport record, or null. */
    function passportLoad(PDO $pdo, int $userId): ?array {
        if (!passportTableReady($pdo)) return null;
        $st = $pdo->prepare("SELECT * FROM applicant_passports WHERE user_id = ? LIMIT 1");
        $st->execute([$userId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Plain status of the passport: [key, label]
     *   none      Not provided yet
     *   pending   Passport still pending (applying / renewing)
     *   no_copy   Available, copy not uploaded
     *   review    Available, copy awaiting review
     *   approved  Available, verified
     *   rejected  Copy rejected, upload again
     */
    function passportState(?array $p): array {
        if (!$p) return ['none', 'Not provided yet'];
        if (($p['availability'] ?? '') !== 'available') return ['pending', 'Passport still pending'];
        if (empty($p['file_path'])) return ['no_copy', 'Available. Copy not uploaded'];
        return match (strtolower((string)$p['status'])) {
            'approved' => ['approved', 'Available. Verified by admin'],
            'rejected' => ['rejected', 'Copy rejected. Please upload again'],
            default    => ['review',   'Available. Awaiting review'],
        };
    }
}