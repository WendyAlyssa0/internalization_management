<?php
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=my_applications');
    exit;
}

/* Safely get the page variable to prevent undefined errors */
$currentPage = $page ?? 'my_applications';
require_once __DIR__ . '/../config/application_documents.php';
if (!function_exists('wfDocumentsUnlocked') && is_file(__DIR__ . '/../config/application_workflow.php')) {
    require_once __DIR__ . '/../config/application_workflow.php';
}
/* Requirements apply per participant type (student / faculty / non-teaching) */
$docTypeKey = applicantTypeKey($user ?? []);
$docTypePr  = appDocTypeSql('pr', $docTypeKey);
$docTypePr2 = appDocTypeSql('pr2', $docTypeKey);

$applications = [];
$loadError    = false;
try {
    $stmt = $pdo->prepare("
        SELECT
            a.id,
            a.program_id,
            a.status,
            a.created_at,
            (SELECT COUNT(*) FROM program_requirements pr
              WHERE pr.program_id = a.program_id AND pr.is_required = 1 AND $docTypePr) AS req_total,
            (SELECT COUNT(DISTINCT ud.requirement_id) FROM user_documents ud
              INNER JOIN program_requirements pr2 ON pr2.id = ud.requirement_id
              WHERE ud.user_id = a.applicant_id AND pr2.program_id = a.program_id AND pr2.is_required = 1 AND $docTypePr2
                AND (ud.application_id = a.id OR ud.application_id IS NULL)
                AND COALESCE(ud.status, 'pending') <> 'rejected') AS req_done,
            (SELECT COUNT(*) FROM program_requirements pr3
              WHERE pr3.program_id = a.program_id AND pr3.is_required = 1 AND " . prCol('pr3', 'submit_with_application', '0') . " = 1
                AND " . appDocTypeSql('pr3', $docTypeKey) . "
                AND NOT EXISTS (SELECT 1 FROM user_documents ud3 WHERE ud3.requirement_id = pr3.id AND ud3.user_id = a.applicant_id
                                AND (ud3.application_id = a.id OR ud3.application_id IS NULL) AND COALESCE(ud3.status, 'pending') <> 'rejected')) AS ask_now,
            p.program_name,
            p.start_date,
            p.end_date,
            p.partner_id,
            p.country_id,
            partner.institution_name AS partner_institution,
            country.country_name AS country_name
        FROM applications a
        LEFT JOIN programs p ON p.id = a.program_id
        LEFT JOIN partners partner ON partner.id = p.partner_id
        LEFT JOIN countries country ON country.id = p.country_id
        WHERE a.applicant_id = ?
        ORDER BY a.created_at DESC, a.id DESC
    ");
    $stmt->execute([$userId]);
    $applications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('My applications: ' . $e->getMessage());
    $loadError = true;
}

/* Status -> filter group */
$appGroup = static function (string $s): string {
    return match ($s) {
        'approved', 'traveling' => 'active',
        'completed'             => 'done',
        'rejected'              => 'rejected',
        default                 => 'waiting',
    };
};
$groupCounts = ['waiting' => 0, 'active' => 0, 'done' => 0, 'rejected' => 0];
foreach ($applications as $a) {
    $groupCounts[$appGroup(strtolower((string)($a['status'] ?? '')))]++;
}
$appsTotal = count($applications);
$fmtDay = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M j, Y', $t) : '';
?>

<link rel="stylesheet" href="../asset/css/user/user_my_applications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_my_applications.css') ?>">

<section class="content-card apps-page" aria-labelledby="applications-title">
    <header class="e-title">
        <div>
            <h2 id="applications-title">My applications</h2>
            <p><?= h(site_text('portal_intro_applications')) ?></p>
        </div>
        <?php if ($applications): ?><a class="e-btn" href="?page=available_programs"><i class="fa-solid fa-plus" aria-hidden="true"></i> <span>Apply<span class="e-wide"> to a program</span></span></a><?php endif; ?>
    </header>

    <?php
    $listFlash = $_SESSION['apply_flash'] ?? null;
    unset($_SESSION['apply_flash']);
    if ($listFlash): ?>
        <div class="wf-panel wf-<?= ($listFlash['type'] ?? '') === 'success' ? 'success' : 'danger' ?>" role="status">
            <i class="fa-solid <?= ($listFlash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
            <div><p><?= h($listFlash['msg'] ?? '') ?></p></div>
        </div>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="wf-panel wf-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <div><p>Your applications could not be loaded right now. Please refresh the page or try again later.</p></div>
        </div>
    <?php elseif (!$applications): ?>
        <div class="empty-state ma-card">
            <div class="ma-tile" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></div>
            <h4>No applications yet</h4>
            <p>You haven't applied for any programs yet. Browse the programs that are open for you to get started.</p>
            <a href="?page=available_programs" class="ma-btn primary">
                Browse programs <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    <?php else: ?>
        <?php if ($appsTotal > 1): ?>
            <div class="e-seg" role="group" aria-label="Filter applications">
                <button type="button" class="active" data-filter="all" aria-pressed="true">All <b><?= $appsTotal ?></b></button>
                <?php foreach (['waiting' => 'In review', 'active' => 'Approved', 'done' => 'Completed', 'rejected' => 'Not approved'] as $gKey => $gLabel):
                    if (!$groupCounts[$gKey]) continue; ?>
                    <button type="button" data-filter="<?= $gKey ?>" aria-pressed="false"><?= h($gLabel) ?> <b><?= $groupCounts[$gKey] ?></b></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="app-list">
            <?php foreach ($applications as $application):
                $status = strtolower((string)($application['status'] ?? '')) ?: 'submitted';
                $s        = wfNormalize($status);
                $reqTotal = (int)$application['req_total'];
                $reqDone  = min($reqTotal, (int)$application['req_done']);
                $docsLeft = $reqTotal - $reqDone;
                $askNow   = in_array($s, ['submitted', 'under_review'], true) ? (int)$application['ask_now'] : 0;   // asked before approval, not sent yet
                $appId    = (int)$application['id'];
                /* Badge: [class, label] */
                [$badge, $badgeText] = match ($s) {
                    'approved'  => ['is-ok', 'Approved'],
                    'traveling' => ['is-ok', 'Traveling'],
                    'completed' => ['is-ok', 'Completed'],
                    'rejected'  => ['is-no', 'Not approved'],
                    default     => ['is-wait', $s === 'under_review' ? 'In review' : 'Sent'],
                };
                /* Where it is on the bar: Sent, Review, Documents, Travel, Program */
                $at = match ($s) { 'approved' => $docsLeft > 0 ? 2 : 3, 'traveling' => 4, 'completed' => 5, 'rejected' => -1, default => 1 };
                /* What to do next: [bold, text, button label, link, main button?] */
                $next = match (true) {
                    $s === 'approved' && $docsLeft > 0 => ['Next:', "upload your documents. {$reqDone} of {$reqTotal} sent.", 'Upload documents', '?page=documents&application=' . $appId, true],
                    $s === 'approved'  => ['Next:', 'check your travel details.', 'Travel details', '?page=travel_information&id=' . $appId, true],
                    $s === 'traveling' => ['Next:', 'send your weekly report.', 'Open Post-program', '?page=post_program&application=' . $appId, true],
                    $s === 'completed' => ['Finished.', 'You completed this program.', '', '', false],
                    $s === 'rejected'  => ['Not approved.', 'You can apply to another program.', 'See programs', '?page=available_programs', false],
                    $askNow > 0        => ['Next:', 'send ' . ($askNow === 1 ? '1 document' : $askNow . ' documents') . '. The office opens it before approving.', 'Upload documents', '?page=documents&application=' . $appId, true],
                    $reqTotal > 0      => ['Nothing to do now.', 'We will tell you when there is a decision.', "See requirements ({$reqTotal})", '?page=documents&application=' . $appId, false],
                    default            => ['Nothing to do now.', 'We will tell you when there is a decision.', '', '', false],
                };
                $partnerInst = $application['partner_institution'] ?? null;
                $countryName = $application['country_name'] ?? null;
                $startDay    = $fmtDay($application['start_date'] ?? null);
                $endDay      = $fmtDay($application['end_date'] ?? null);
                $appliedDay  = $fmtDay($application['created_at'] ?? null);
            ?>
                <article class="acard <?= $badge ?>" data-group="<?= h($appGroup($status)) ?>">
                    <div class="acard-main">
                        <div class="acard-top">
                            <div>
                                <h3><?= h($application['program_name'] ?? 'Program unavailable') ?></h3>
                                <p class="c-tags">
                                    <?php foreach ([['fa-building-columns', $partnerInst], ['fa-location-dot', $countryName], ['fa-calendar', $startDay && $endDay ? $startDay . ' to ' . $endDay : ''], ['fa-paper-plane', $appliedDay ? 'Applied ' . $appliedDay : '']] as [$tIcon, $tText]): if (!$tText) continue; ?>
                                    <span><i class="fa-solid <?= $tIcon ?>" aria-hidden="true"></i> <?= h($tText) ?></span>
                                    <?php endforeach; ?>
                                </p>
                            </div>
                            <span class="e-tag <?= $badge ?>"><?= $badgeText ?></span>
                        </div>
                        <?php if ($at >= 0): ?>
                        <ol class="c-steps" aria-label="Progress">
                            <?php foreach ([['Sent', 'fa-paper-plane'], ['Review', 'fa-magnifying-glass'], ['Documents', 'fa-folder-open'], ['Travel', 'fa-plane'], ['Program', 'fa-earth-asia']] as $si => [$sl, $sIcon]): ?>
                                <li class="<?= $si < $at ? 'is-done' : ($si === $at ? 'is-now' : '') ?>"<?= $si === $at ? ' aria-current="step"' : '' ?>><span aria-hidden="true"><i class="fa-solid <?= $si < $at ? 'fa-check' : $sIcon ?>"></i></span><b><?= $sl ?></b><?php if ($si < $at): ?><span class="sr-only"> (done)</span><?php endif; ?></li>
                            <?php endforeach; ?>
                        </ol>
                        <?php endif; ?>
                        <div class="acard-foot">
                            <p><b><?= h($next[0]) ?></b> <?= h($next[1]) ?></p>
                            <div class="e-acts">
                                <a class="e-btn is-line" href="?page=my_application_detail&id=<?= $appId ?>">View details</a>
                                <?php if ($next[2] !== ''): ?><a class="e-btn <?= $next[4] ? '' : 'is-line' ?>" href="<?= h($next[3]) ?>"><?= h($next[2]) ?></a><?php endif; ?>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
            <div class="e-card e-none" id="maNone" style="display:none">No applications in this group.</div>
        </div>
    <?php endif; ?>
</section>

<script src="../asset/js/user/user_my_applications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/user_my_applications.js') ?>"></script>