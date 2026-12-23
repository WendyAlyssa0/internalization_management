<?php
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=my_applications');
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

<link rel="stylesheet" href="../asset/css/user/my_applications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/my_applications.css') ?>">

<section class="content-card apps-page" aria-labelledby="applications-title">
    <header class="apps-header ma-card">
        <div class="apps-head-copy">
            <div class="ma-tile" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></div>
            <div>
                <h2 id="applications-title"><?= $currentPage === 'application_status' ? 'Application Status' : 'My Applications' ?></h2>
                <p><?= h(site_text('portal_intro_applications')) ?></p>
            </div>
        </div>
        <?php if ($applications): ?>
            <div class="apps-stats">
                <div class="apps-stat"><strong><?= $appsTotal ?></strong><span>Total</span></div>
                <div class="apps-stat"><strong><?= $groupCounts['waiting'] ?></strong><span>In review</span></div>
                <div class="apps-stat"><strong><?= $groupCounts['active'] ?></strong><span>Approved</span></div>
            </div>
        <?php endif; ?>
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
            <div class="ma-filter" role="group" aria-label="Filter applications">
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
                /* Status -> [badge class, card class, icon] */
                [$badgeClass, $cardClass, $badgeIcon] = match ($status) {
                    'approved'     => ['badge-approved',  'is-approved',  'fa-circle-check'],
                    'traveling'    => ['badge-traveling', 'is-traveling', 'fa-plane-departure'],
                    'completed'    => ['badge-completed', 'is-completed', 'fa-flag-checkered'],
                    'rejected'     => ['badge-rejected',  'is-rejected',  'fa-circle-xmark'],
                    'under_review' => ['badge-review',    'is-review',    'fa-magnifying-glass'],
                    default        => ['badge-pending',   'is-pending',   'fa-clock'],
                };
                $partnerInst = $application['partner_institution'] ?? null;
                $countryName = $application['country_name'] ?? null;
                $startDay    = $fmtDay($application['start_date'] ?? null);
                $endDay      = $fmtDay($application['end_date'] ?? null);
                $appliedDay  = $fmtDay($application['created_at'] ?? null);
            ?>
                <article class="app-card ma-card <?= $cardClass ?>" data-group="<?= h($appGroup($status)) ?>">
                    <div class="app-info">
                        <div class="app-title"><?= h($application['program_name'] ?? 'Program unavailable') ?></div>
                        <div class="app-meta">
                            <?php if ($partnerInst): ?>
                                <span><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($partnerInst) ?></span>
                            <?php endif; ?>
                            <?php if ($countryName): ?>
                                <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h($countryName) ?></span>
                            <?php endif; ?>
                            <?php if ($startDay && $endDay): ?>
                                <span><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= h($startDay) ?> – <?= h($endDay) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($appliedDay): ?>
                            <span class="app-applied">Applied <?= h($appliedDay) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="app-status">
                        <span class="status-badge <?= $badgeClass ?>">
                            <i class="fa-solid <?= $badgeIcon ?>" aria-hidden="true"></i>
                            <?= h(ucfirst(str_replace('_', ' ', $status))) ?>
                        </span>
                        <?php if (wfDocumentsUnlocked($status)): ?>
                            <a class="ma-btn primary" href="?page=documents&application=<?= (int)$application['id'] ?>">
                                <i class="fa-solid fa-file-arrow-up" aria-hidden="true"></i> Upload documents
                            </a>
                        <?php elseif ($status !== 'rejected' && (int)$application['req_total'] > 0): ?>
                            <?php /* Sir Kim: requirements and their templates are visible before approval */ ?>
                            <a class="ma-btn ghost" href="?page=documents&application=<?= (int)$application['id'] ?>">
                                <i class="fa-solid fa-list-check" aria-hidden="true"></i> Requirements (<?= (int)$application['req_total'] ?>)
                            </a>
                        <?php endif; ?>
                        <a class="ma-btn <?= wfDocumentsUnlocked($status) ? 'ghost' : 'primary' ?>" href="?page=my_application_detail&id=<?= (int)$application['id'] ?>">
                            View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </a>
                    </div>

                    <?= wfRenderStepper($status, ['done' => (int)$application['req_done'], 'total' => (int)$application['req_total']]) ?>
                    <p class="app-next"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><strong>Next:</strong> <?= h(wfBanner($status)[2]) ?>.</span></p>
                </article>
            <?php endforeach; ?>
            <div class="ma-card ma-none" id="maNone">No applications in this group.</div>
        </div>
    <?php endif; ?>
</section>

<script src="../asset/js/user/my_applications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/my_applications.js') ?>"></script>