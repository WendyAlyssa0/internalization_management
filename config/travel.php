<?php
/**
 * Travel requirements with an approval step, like the other documents:
 *
 *   applicant submits travel details + travel document (e-ticket, itinerary or travel authority)
 *     -> review_status 'pending'
 *   the Internationalization Office reviews it (admin/travel_information.php)
 *     -> 'approved', or 'incomplete' with a remark telling the applicant what to fix
 *   an incomplete record can be corrected and resubmitted (back to 'pending').
 *
 * The flight number is optional. Columns: database/migrations/migration_client_feedback_dec2026.sql.
 */

if (!function_exists('travelReviewReady')) {

    define('TRAVEL_MAX_BYTES', 5 * 1024 * 1024);

    /** True when travel_information has the review columns. */
    function travelReviewReady(PDO $pdo): bool {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = (bool)$pdo->query("SHOW COLUMNS FROM travel_information LIKE 'review_status'")->fetchColumn();
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** Review status of a travel record: [key, label, icon]. key: none | pending | approved | incomplete */
    function travelReviewState(?array $travel): array {
        if (!$travel) return ['none', 'Not submitted yet', 'fa-circle'];
        return match (strtolower((string)($travel['review_status'] ?? 'pending'))) {
            'approved'   => ['approved', 'Approved', 'fa-circle-check'],
            'incomplete' => ['incomplete', 'Incomplete: please comply', 'fa-triangle-exclamation'],
            default      => ['pending', 'Submitted · pending review', 'fa-clock'],
        };
    }

    /** Validates a travel document upload (PDF, JPG or PNG up to 5 MB). Returns [error|null, extension]. */
    function travelValidateUpload(int $error, string $tmp, int $size): array {
        if ($error === UPLOAD_ERR_NO_FILE) return ['Please attach your travel document.', ''];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) return ['The file is larger than 5 MB.', ''];
        if ($error !== UPLOAD_ERR_OK) return ['The upload failed. Please try again.', ''];
        if ($size <= 0 || $size > TRAVEL_MAX_BYTES) return ['The file must be up to 5 MB.', ''];
        if (!is_uploaded_file($tmp)) return ['Invalid upload.', ''];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($mime === 'application/pdf') {
            $fh = @fopen($tmp, 'rb');
            $head = $fh ? (string)fread($fh, 5) : '';
            if ($fh) fclose($fh);
            return $head === '%PDF-' ? [null, 'pdf'] : ['The file is not a valid PDF.', ''];
        }
        if (in_array($mime, ['image/jpeg', 'image/png'], true) && @getimagesize($tmp)) {
            return [null, $mime === 'image/png' ? 'png' : 'jpg'];
        }
        return ['Only PDF, JPG or PNG files are accepted.', ''];
    }

    /** Moves a validated upload into uploads/travel/ (private). Returns the relative path; throws on failure. */
    function travelStoreUpload(string $tmp, string $ext): string {
        $dir = __DIR__ . '/../uploads/travel/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Upload folder unavailable: ' . $dir);
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . $name)) {
            throw new RuntimeException('Could not move the uploaded file.');
        }
        return 'uploads/travel/' . $name;
    }

    function travelDeleteFile(?string $relative): void {
        if (!is_string($relative) || !str_starts_with($relative, 'uploads/travel/') || str_contains($relative, '..')) return;
        $full = __DIR__ . '/../' . $relative;
        if (is_file($full) && !@unlink($full)) error_log('Could not delete travel file: ' . $full);
    }
}
