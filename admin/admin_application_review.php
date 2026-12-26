<?php
/**
 * admin/admin_application_review.php: the review page of one application (admin_dashboard.php?page=applications&open=12).
 * Loaded by admin/admin_applications.php.   Script: asset/js/admin/admin_application_review.js   Look: asset/css/admin/admin_applications.css
 *
 * Left: the documents. Middle: the document, opened inside the page. Right: what to compare, and the decision.
 * Approve stays locked until every document was opened (admin_application_files.php; the server checks it again).
 */
require_once __DIR__ . '/admin_staff_guard.php';
if (!isset($pdo, $csrfToken)) {   // opened as its own address
    header('Location: admin_dashboard.php?page=applications');
    exit;
}
require_once __DIR__ . '/admin_application_files.php';

$appId = (int)$_GET['open'];
$st = $pdo->prepare("
    SELECT a.*, p.program_name, p.start_date, p.end_date, pr.institution_name AS partner, c.country_name,
           TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name, u.email, u.program AS degree_program,
           COALESCE(NULLIF(u.account_type, ''), u.user_role) AS type, cp.campus_name
    FROM applications a
    LEFT JOIN users u ON u.id = a.applicant_id
    LEFT JOIN campuses cp ON cp.id = u.campus_id
    LEFT JOIN programs p ON p.id = a.program_id
    LEFT JOIN partners pr ON pr.id = p.partner_id
    LEFT JOIN countries c ON c.id = p.country_id
    WHERE a.id = ?");
$st->execute([$appId]);
$app = $st->fetch(PDO::FETCH_ASSOC);

$css = '<link rel="stylesheet" href="../asset/css/admin/admin_applications.css?v=' . (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_applications.css') . '">';
if (!$app || (adminCampusId() > 0 && !adminCampusOwns($pdo, 'applications', $appId))) {
    echo $css . '<div class="tp mk apps"><div class="k-card"><div class="u-none"><span class="u-ico" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></span><h3>Application not found</h3>'
       . '<p class="u-s">It may be deleted, or it belongs to another campus.</p><a class="u-btn" href="?page=applications">See all applications</a></div></div></div>';
    return;
}

$who = $app['name'] ?: 'Unknown';
[$stLabel, $stClass] = adminAppStatus($app['status']);
$waiting   = in_array($stLabel, ['New', 'In review'], true);
$canDecide = $waiting && canDecideApplications();
$check     = applicationFiles($pdo, $appId);
$needed    = array_filter($check['files'], static fn($f) => !in_array($f['state'], ['none', 'gone'], true));
$seen      = count(array_filter($needed, static fn($f) => $f['state'] === 'seen'));
$day       = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M j, Y', $t) : '';
$campus    = trim(preg_replace('/\s+campus$/i', '', (string)$app['campus_name']));
$place     = (string)($app['country_name'] ?? '');
$inbound   = strtolower((string)$app['mobility_type']) === 'inbound';

/* Previous and next: the applications that wait, the oldest first */
$queue = applicationQueue($pdo, adminCampusId());
$ids   = array_map(static fn($q) => (int)$q['id'], $queue);
$at    = array_search($appId, $ids, true);
$prev  = $at !== false && $at > 0 ? $ids[$at - 1] : 0;
$next  = $at !== false ? ($ids[$at + 1] ?? 0) : ($ids[0] ?? 0);
$after = $next ?: (int)(array_values(array_diff($ids, [$appId]))[0] ?? 0);   // where "Next applicant" goes
$link  = static fn(int $id): string => '?page=applications&open=' . $id;

/* Who decided, from the Audit Trail */
$by = '';
if (!$waiting) {
    $st = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) FROM audit_trail t LEFT JOIN users u ON u.id = t.user_id
                         WHERE t.action = 'update_application_status' AND t.description IN (?, ?) ORDER BY t.id DESC LIMIT 1");
    $st->execute(['Application #' . $appId . ' changed to approved', 'Application #' . $appId . ' changed to rejected']);
    $by = (string)$st->fetchColumn();
}
$docsOpen = in_array($stLabel, ['Approved', 'Traveling', 'Completed'], true);

/* Where it is now: the steps before $now are done */
$now  = ['Approved' => $app['documents_status'] === 'complete' ? 3 : 2, 'Traveling' => 3, 'Completed' => 5][$stLabel] ?? 1;
$stop = in_array($stLabel, ['Not approved', 'Cancelled'], true);

/* The passport, beside the passport copy */
$passport = passportLoad($pdo, (int)$app['applicant_id']);
$expires  = (string)($passport['expiry_date'] ?? '');
$tripEnd  = (string)($app['end_date'] ?? '');
$valid = null;   // [good or bad, text]
if ($expires !== '' && strtotime($expires)) {
    if ($expires < date('Y-m-d'))                  $valid = [false, 'This passport has expired'];
    elseif ($tripEnd === '' || !strtotime($tripEnd)) $valid = null;
    elseif ($expires >= $tripEnd)                   $valid = [true, 'Valid for the whole trip'];
    else                                            $valid = [false, 'Expires before the trip ends (' . $day($tripEnd) . ')'];
}
$forPassport = [
    'Name'            => $who,
    'Passport number' => $passport['passport_number'] ?? '',
    'Issued by'       => $passport['issuing_country'] ?? '',
    'Expires'         => $day($expires),
];
$forLetter = [
    'Program'        => $app['program_name'] ?? '',
    'School'         => $app['partner'] ?: ($app['institution'] ?? ''),
    'Degree program' => $app['degree_program'] ?? '',
    'Term'           => implode(', ', array_filter([$app['semester'] ?? '', $app['school_year'] ?? ''])),
    'Purpose'        => $app['reason'] ?? '',
];
$lines = static function (array $rows): string {
    $out = '';
    foreach ($rows as $label => $value) if (trim((string)$value) !== '') $out .= '<div' . ($label === 'Purpose' ? ' class="is-text"' : '') . '><dt>' . h($label) . '</dt><dd>' . nl2br(h($value)) . '</dd></div>';
    return $out ?: '<div><dt>Nothing to compare</dt><dd>The applicant gave no details.</dd></div>';
};
$hasFiles = (bool)array_filter($check['files'], static fn($f) => $f['href']);
$note = !$canDecide ? '' : ($check['left'] > 0 ? $check['why'] : 'You can decide now.');
?>
<?= $css ?>

<div class="tp mk apps ap-page<?= $canDecide ? ' can-decide' : '' ?>" id="review">
    <div class="ap-top">
        <a class="ap-sq" href="?page=applications" aria-label="Back to all applications"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></a>
        <h2><?= $waiting && canDecideApplications() ? 'Review application' : 'Application' ?><?php if ($at !== false): ?> <small><?= $at + 1 ?> of <?= count($ids) ?></small><?php endif; ?></h2>
        <?php if ($at !== false && count($ids) > 1): foreach ([['Previous application', 'left', $prev], ['Next application', 'right', $next]] as [$text, $side, $to]): ?>
        <?php if ($to): ?><a class="ap-sq" href="<?= h($link($to)) ?>" aria-label="<?= $text ?>"><i class="fa-solid fa-chevron-<?= $side ?>" aria-hidden="true"></i></a>
        <?php else: ?><span class="ap-sq is-off" aria-hidden="true"><i class="fa-solid fa-chevron-<?= $side ?>"></i></span><?php endif; endforeach; endif; ?>
    </div>

    <header class="ap-head">
        <div class="ap-id">
            <span class="ap-ini" aria-hidden="true"><?= h(adminInitials($who)) ?></span>
            <div class="ap-nm"><h3><span><?= h($who) ?></span> <span class="u-tag <?= h($stClass) ?>"><?= h($stLabel) ?></span></h3><p><?= h($app['email'] ?? '') ?></p></div>
            <dl>
                <div><dt>Program</dt><dd><?= h($app['program_name'] ?: 'Not set') ?></dd></div>
                <div><dt><?= $inbound ? 'Coming from' : 'Going to' ?></dt><dd><?= h($place ?: 'Not set') ?></dd></div>
                <div><dt>Type</dt><dd><?= h(ucfirst((string)$app['type']) ?: 'Not set') ?></dd></div>
                <div><dt>Campus</dt><dd><?= h($campus ?: 'Not set') ?></dd></div>
            </dl>
        </div>
        <ol class="ap-steps" aria-label="Progress">
            <?php foreach (['Applied', 'Review', 'Documents', 'Travel', 'Done'] as $i => $step):
                $cls = $i < $now ? 'is-done' : ($i === $now ? ($stop ? 'is-stop' : 'is-now') : ''); ?>
            <li class="<?= $cls ?>"<?= $i === $now ? ' aria-current="step"' : '' ?>><i<?= $cls === 'is-done' ? ' class="fa-solid fa-check"' : ($cls === 'is-stop' ? ' class="fa-solid fa-xmark"' : '') ?> aria-hidden="true"><?= in_array($cls, ['is-done', 'is-stop'], true) ? '' : $i + 1 ?></i><?= $step ?></li>
            <?php endforeach; ?>
        </ol>
    </header>

    <div class="ap-grid">
        <section class="k-card ap-files" aria-labelledby="apDocs">
            <h4 id="apDocs">Documents <span id="apSeen"<?= $needed ? '' : ' hidden' ?>><?= $seen ?> of <?= count($needed) ?></span></h4>
            <div id="apList">
            <?php foreach ($check['files'] as $i => $f):
                $pass = $f['name'] === 'Passport copy';
                $icon = $pass ? 'fa-passport' : (in_array($f['type'], ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) ? 'fa-image' : 'fa-file-lines'); ?>
                <button type="button" class="ap-doc is-<?= h($f['state']) ?>" data-i="<?= $i ?>"<?= $f['href'] ? '' : ' disabled' ?>><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><span><b><?= h($f['name']) ?></b><small><?= h($f['note']) ?></small></span></button>
            <?php endforeach; ?>
            <?php if (!$check['files']): ?><p class="ap-empty">This program asks for no documents before approval.</p><?php endif; ?>
            </div>
        </section>

        <section class="k-card ap-view" id="apView" aria-label="Document">
            <div class="ap-vbar"><b id="apName"><?= $hasFiles ? 'Opening...' : 'No document' ?></b>
                <button type="button" id="apLess" aria-label="Smaller" disabled><i class="fa-solid fa-minus" aria-hidden="true"></i></button>
                <button type="button" id="apMore" aria-label="Bigger" disabled><i class="fa-solid fa-plus" aria-hidden="true"></i></button>
                <button type="button" id="apFull" aria-label="Full screen" disabled><i class="fa-solid fa-expand" aria-hidden="true"></i></button>
                <a id="apSave" aria-label="Download" hidden><i class="fa-solid fa-download" aria-hidden="true"></i></a></div>
            <div class="ap-paper" id="apPaper" tabindex="0" aria-live="polite"><p class="ap-say"><?= $hasFiles ? 'Opening the document...' : 'There is no document to open yet.' ?></p></div>
        </section>

        <div class="ap-side">
            <section class="k-card ap-check" aria-labelledby="apCheck">
                <h4 id="apCheck">Check with the form</h4>
                <dl data-for="letter"><?= $lines($forLetter) ?></dl>
                <dl data-for="passport" hidden><?= $lines($forPassport) ?><?php if ($valid): ?><div class="<?= $valid[0] ? 'is-good' : 'is-bad' ?>"><dt class="u-sr">Passport</dt><dd><i class="fa-solid <?= $valid[0] ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i> <?= h($valid[1]) ?></dd></div><?php endif; ?></dl>
            </section>

            <?php if ($canDecide): ?>
            <section class="ap-decide<?= $check['left'] > 0 ? '' : ' is-ready' ?>" id="apDecide" aria-labelledby="apDec">
                <h4 id="apDec">Decision <span id="apCount"<?= $needed ? '' : ' hidden' ?>><?= $seen ?> of <?= count($needed) ?> opened</span></h4>
                <div class="ap-line" aria-hidden="true"<?= $needed ? '' : ' hidden' ?>><i id="apLine" style="width:<?= $needed ? (int)round($seen / count($needed) * 100) : 100 ?>%"></i></div>
                <p id="apNote" role="status"><?= h($note) ?></p>
                <div class="ap-btns">
                    <button type="button" class="ap-yes" id="apYes"<?= $check['left'] > 0 ? ' disabled' : '' ?>><i class="fa-solid <?= $check['left'] > 0 ? 'fa-lock' : 'fa-check' ?>" aria-hidden="true"></i> Approve</button>
                    <button type="button" class="ap-no" id="apNo">Not approve</button>
                </div>
            </section>
            <?php else: ?>
            <section class="k-card ap-check" aria-labelledby="apRes">
                <h4 id="apRes"><?= $waiting ? 'Decision' : 'Result' ?></h4>
                <dl>
                    <?php if ($waiting): ?><div><dt>Not decided yet</dt><dd>Only the Internationalization Office can approve.</dd></div>
                    <?php else: ?>
                    <div><dt><?= $stop ? 'Not approved by' : 'Approved by' ?></dt><dd><?= h(implode(', ', array_filter([$by, $day($app['reviewed_at'])])) ?: 'Not recorded') ?></dd></div>
                    <?php if ($stop && trim((string)$app['notes']) !== ''): ?><div class="is-text"><dt>Reason</dt><dd><?= nl2br(h($app['notes'])) ?></dd></div><?php endif; endif; ?>
                    <div><dt>Applied</dt><dd><?= h($day($app['created_at'])) ?></dd></div>
                </dl>
                <?php if ($docsOpen): ?><a class="u-btn ap-wide" href="?page=documents&amp;application_id=<?= $appId ?>"><i class="fa-solid fa-folder-open" aria-hidden="true"></i> Check documents</a><?php endif; ?>
            </section>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
window.REVIEW_DATA = <?= json_encode([
    'id'      => $appId,
    'csrf'    => $csrfToken,
    'name'    => $who,
    'program' => (string)($app['program_name'] ?? ''),
    'me'      => trim((string)($_SESSION['first_name'] ?? $_SESSION['name'] ?? '')),
    'check'   => $check,
    'decide'  => $canDecide,
    'next'    => $after ? $link($after) : '',
    'reasons' => APPLICATION_REASONS,
    'pdf'     => '../asset/js/pdfjs/',
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
</script>
<script src="../asset/js/admin/admin_application_review.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_application_review.js') ?>"></script>
