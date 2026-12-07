<?php
/**
 * Post-program submissions (applicant side).
 *
 * After the program, the participant submits for each application:
 *   narrative_report  Narrative report                          PDF, one file
 *   evaluation        Program evaluation                        PDF, one file
 *   certificate       Certificate of participation/completion   PDF, one file
 *   documentation     Photos and documentation                  JPG / PNG / PDF, several files
 *
 * Submissions open once the program has started (application approved and the
 * program start date reached) or the application is Traveling / Completed.
 * Templates come from the Forms library (forms.post_program_item).
 * Files are reviewed on the admin Documents page (source "postprogram").
 *
 * Tables: post_program_submissions, forms.post_program_item
 * (config/migration_add_post_program.sql).
 */
require_once __DIR__ . '/application_workflow.php';
require_once __DIR__ . '/application_documents.php';

if (!function_exists('ppItems')) {

    define('PP_MAX_BYTES', 5 * 1024 * 1024);
    define('PP_MAX_DOCUMENTATION_FILES', 20);

    /**
     * The post-program items, in display order.
     * Inbound participants submit a narrative report, an evaluation and other requested
     * documentation; their certificate is issued by PSU, so it is not asked for.
     */
    function ppItems(bool $inbound = false): array {
        $items = ppAllItems();
        if ($inbound) {
            unset($items['certificate']);
            $items['narrative_report']['help'] = 'Describe your stay at PSU: your activities, what you learned, and your experience with the university.';
            $items['evaluation']['help']       = 'Complete the evaluation of the program and your stay at PSU, sign it, and upload it.';
            $items['documentation']['label']   = 'Photos and other requested documentation';
            $items['documentation']['help']    = 'Photos of your activities and any other documentation the university asked you for. Add a short caption to each.';
        }
        return $items;
    }

    function ppAllItems(): array {
        return [
            'narrative_report' => [
                'label'    => 'Narrative report',
                'icon'     => 'fa-file-pen',
                'help'     => 'Describe your activities, what you learned, and how the program benefits you and the university.',
                'multiple' => false,
                'images'   => false,
            ],
            'evaluation' => [
                'label'    => 'Program evaluation',
                'icon'     => 'fa-clipboard-check',
                'help'     => 'Complete the evaluation form for the program and the host institution, sign it, and upload it.',
                'multiple' => false,
                'images'   => false,
            ],
            'certificate' => [
                'label'    => 'Certificate of participation / completion',
                'icon'     => 'fa-award',
                'help'     => 'Scan the certificate issued by the host institution.',
                'multiple' => false,
                'images'   => false,
            ],
            'documentation' => [
                'label'    => 'Photos and documentation',
                'icon'     => 'fa-images',
                'help'     => 'Photos of activities and other documentation requested by the university (attendance sheets, programs, outputs). Add a short caption to each.',
                'multiple' => true,
                'images'   => true,
            ],
        ];
    }

    /** True when the post-program tables exist. */
    function ppReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = (bool)$pdo->query("SHOW TABLES LIKE 'post_program_submissions'")->fetchColumn();
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /**
     * Whether submissions are open for an application: [open, reason when closed].
     * Open when Traveling / Completed, or Approved and the program has started.
     */
    function ppOpenState(string $appStatus, ?string $startDate): array {
        $s = wfNormalize($appStatus);
        if (in_array($s, ['traveling', 'completed'], true)) return [true, ''];
        if ($s === 'approved') {
            if ($startDate && strtotime($startDate) <= strtotime('today')) return [true, ''];
            return [false, $startDate
                ? 'Post-program submissions open when your program starts on ' . date('M d, Y', strtotime($startDate)) . '.'
                : 'Post-program submissions open when your program starts.'];
        }
        if ($s === 'rejected') return [false, 'This application was not approved, so there is nothing to submit.'];
        return [false, 'Post-program submissions open after your application is approved and the program starts.'];
    }

    /**
     * Submissions of one application (or, with $inbound, of one inbound participant record),
     * grouped by item (newest first).
     */
    function ppSubmissions(PDO $pdo, int $ownerId, int $userId, bool $inbound = false): array {
        $out = array_fill_keys(array_keys(ppItems($inbound)), []);
        if (!ppReady($pdo)) return $out;
        $col = $inbound ? 'inbound_id' : 'application_id';
        static $hasRemark = null;
        $hasRemark ??= (bool)$pdo->query("SHOW COLUMNS FROM post_program_submissions LIKE 'remark'")->fetchColumn();
        $st = $pdo->prepare("
            SELECT id, item, file_path, original_name, caption, status, uploaded_at, " . ($hasRemark ? 'remark' : 'NULL AS remark') . "
            FROM post_program_submissions
            WHERE $col = ? AND user_id = ?
            ORDER BY uploaded_at DESC, id DESC
        ");
        $st->execute([$ownerId, $userId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($out[$row['item']])) $out[$row['item']][] = $row;
        }
        return $out;
    }

    /**
     * Status of one item: [key, label, icon] using the same words as the forms page.
     *   missing / attention / submitted / approved
     */
    function ppItemStatus(array $files, bool $open): array {
        if (!$files) {
            return $open
                ? ['attention', 'Needs attention: not submitted yet', 'fa-circle-exclamation']
                : ['missing', 'Not submitted', 'fa-circle'];
        }
        $states = array_map(static fn($f) => strtolower((string)$f['status']), $files);
        if (in_array('rejected', $states, true)) return ['attention', 'Needs attention: a file was rejected', 'fa-triangle-exclamation'];
        if (in_array('pending', $states, true))  return ['submitted', 'Submitted · pending review', 'fa-clock'];
        return ['approved', 'Approved', 'fa-circle-check'];
    }

    /** Template forms from the Forms library: item => [id, form_name]. */
    function ppTemplates(PDO $pdo): array {
        $out = [];
        try {
            $has = (bool)$pdo->query("SHOW COLUMNS FROM forms LIKE 'post_program_item'")->fetchColumn();
            if (!$has) return [];
            $rows = $pdo->query("
                SELECT id, form_name, post_program_item FROM forms
                WHERE status = 'active' AND form_type = 'downloadable'
                  AND file_path LIKE 'uploads/forms/%' AND post_program_item IS NOT NULL
                ORDER BY id DESC
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $out[$r['post_program_item']] ??= ['id' => (int)$r['id'], 'form_name' => (string)$r['form_name']];
            }
        } catch (Throwable $e) {
            error_log('ppTemplates: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Validates one upload for an item. PDF for reports/evaluation/certificate;
     * JPG, PNG or PDF for photos and documentation.
     * Returns [error|null, extension].
     */
    function ppValidateUpload(string $item, int $error, string $tmp, int $size): array {
        $images = !empty(ppItems()[$item]['images']);
        if ($error === UPLOAD_ERR_NO_FILE) return ['Please choose a file.', ''];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) return ['The file is larger than 5 MB.', ''];
        if ($error !== UPLOAD_ERR_OK) return ['The upload failed. Please try again.', ''];
        if ($size <= 0 || $size > PP_MAX_BYTES) return ['Each file must be up to 5 MB.', ''];
        if (!is_uploaded_file($tmp)) return ['Invalid upload.', ''];

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($mime === 'application/pdf') {
            $fh = @fopen($tmp, 'rb');
            $head = $fh ? (string)fread($fh, 5) : '';
            if ($fh) fclose($fh);
            return $head === '%PDF-' ? [null, 'pdf'] : ['The file is not a valid PDF.', ''];
        }
        if ($images && in_array($mime, ['image/jpeg', 'image/png'], true) && @getimagesize($tmp)) {
            return [null, $mime === 'image/png' ? 'png' : 'jpg'];
        }
        return [$images ? 'Only JPG, PNG or PDF files are accepted.' : 'Only PDF files are accepted. Please save or scan the document as a PDF.', ''];
    }

    /** Moves a validated upload into uploads/post_program/. Returns the relative path; throws on failure. */
    function ppStoreUpload(string $tmp, string $ext): string {
        $dir = __DIR__ . '/../uploads/post_program/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Upload folder unavailable: ' . $dir);
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . $name)) {
            throw new RuntimeException('Could not move the uploaded file.');
        }
        return 'uploads/post_program/' . $name;
    }

    /**
     * The narrative report is posted once, at the end of the program (not daily):
     * it opens when the program end date is reached, the travel is completed, or the
     * application is Completed. Returns [open, reason when closed].
     */
    function ppNarrativeOpenState(string $appStatus, ?string $endDate, bool $travelCompleted = false): array {
        $s = wfNormalize($appStatus);
        if ($s === 'completed' || $travelCompleted) return [true, ''];
        if (in_array($s, ['approved', 'traveling'], true)) {
            if ($endDate && strtotime($endDate) <= strtotime('today')) return [true, ''];
            return [false, 'The narrative report is submitted once, at the end of your program'
                . ($endDate ? ' (on or after ' . date('M d, Y', strtotime($endDate)) . ').' : '.')];
        }
        return [false, 'The narrative report opens at the end of your approved program.'];
    }

    /** Saves a narrative report typed in the portal as a UTF-8 text file. Returns the relative path. */
    function ppStoreText(string $text): string {
        $dir = __DIR__ . '/../uploads/post_program/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Upload folder unavailable: ' . $dir);
        }
        $name = bin2hex(random_bytes(16)) . '.txt';
        if (file_put_contents($dir . $name, "\xEF\xBB\xBF" . str_replace(["\r\n", "\r"], "\n", $text)) === false) {
            throw new RuntimeException('Could not save the narrative report.');
        }
        return 'uploads/post_program/' . $name;
    }

    /**
     * After a post-program file is approved: when every post-program item of that application
     * is approved, the program is completed (application status Completed) and the participant is told.
     */
    function ppSyncCompletion(PDO $pdo, int $submissionId): void {
        try {
            $st = $pdo->prepare("SELECT application_id FROM post_program_submissions WHERE id = ?");
            $st->execute([$submissionId]);
            $appId = (int)$st->fetchColumn();
            if ($appId <= 0) return;
            $st = $pdo->prepare("SELECT item, status FROM post_program_submissions WHERE application_id = ?");
            $st->execute([$appId]);
            $byItem = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byItem[$r['item']][] = strtolower((string)$r['status']);
            foreach (array_keys(ppItems()) as $item) {
                $states = $byItem[$item] ?? [];
                if (!$states || array_diff($states, ['approved'])) return; // missing, pending or incomplete
            }
            $up = $pdo->prepare("UPDATE applications SET status = 'completed', updated_at = NOW()
                                 WHERE id = ? AND status IN ('approved', 'traveling')");
            $up->execute([$appId]);
            if ($up->rowCount() > 0) {
                require_once __DIR__ . '/notify.php';
                $u = $pdo->prepare("SELECT applicant_id FROM applications WHERE id = ?");
                $u->execute([$appId]);
                notifyUser($pdo, (int)$u->fetchColumn(), 'approval', 'Program Completed',
                    'All your post-program requirements were approved. Your program is now marked Completed. Congratulations!',
                    '?page=home#my-progress');
            }
        } catch (Throwable $e) {
            error_log('ppSyncCompletion: ' . $e->getMessage());
        }
    }

    /** Deletes a stored post-program file, only inside uploads/post_program/. */
    function ppDeleteFile(?string $relative): void {
        if (!is_string($relative) || !str_starts_with($relative, 'uploads/post_program/') || str_contains($relative, '..')) return;
        $full = __DIR__ . '/../' . $relative;
        if (is_file($full) && !@unlink($full)) error_log('Could not delete post-program file: ' . $full);
    }
}
