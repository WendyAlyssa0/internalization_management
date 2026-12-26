<?php
/**
 * user/user_inbound_home.php: home page for inbound (foreign) participants.
 *
 * Inbound participants do not pre-register. The Internationalization Office added them
 * and assigned their PSU program, so this page shows that program and stay, and what
 * they still need to submit (post-program narrative report, evaluation, documentation).
 *
 * Loaded by user/user_dashboard.php instead of user_home.php when users.account_type = 'Inbound'.
 * Clean style: white header, one card style, soft icon tiles, solid blue buttons.
 */
if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=home');
    exit;
}
require_once __DIR__ . '/../config/inbound.php';
require_once __DIR__ . '/../config/post_program_rules.php';

/* Empty or 0000-00-00 dates show "To be confirmed" */
$ibTime = static function ($d): ?int {
    if (empty($d)) return null;
    $t = strtotime((string)$d);
    return ($t !== false && $t > 0) ? $t : null;
};
$fmt = static fn($d) => ($t = $ibTime($d)) ? date('M d, Y', $t) : 'To be confirmed';

$rec   = inboundRecordForUser($pdo, (int)$userId);
$items = ppItems(true);
$subs  = ($rec && ppReady($pdo)) ? ppSubmissions($pdo, (int)$rec['id'], (int)$userId, true) : array_fill_keys(array_keys($items), []);
[$open, $closedReason] = $rec ? inboundOpenState($rec) : [false, ''];

$stateLabels = [
    'upcoming'  => ['Arriving soon', 'pending'],
    'ongoing'   => ['At PSU now', 'approved'],
    'completed' => ['Stay completed', 'approved'],
];

/* Unread notifications (system messages excluded) */
$unread = [];
try {
    $st = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? AND is_read = 0 AND type <> 'system' ORDER BY created_at DESC, id DESC LIMIT 100");
    $st->execute([(int)$userId]);
    $unread = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Inbound home notifications: ' . $e->getMessage());
}

/* Greeting by time of day (dashboard sets Asia/Manila) */
$hour  = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

/* Stay summary: days until arrival, day X of Y, or completed */
$stayNote = '';
$stayPct  = null;
if ($rec) {
    $today = strtotime(date('Y-m-d'));
    $arr   = $ibTime($rec['arrival_date'] ?? null);
    $dep   = $ibTime($rec['departure_date'] ?? null);
    if ($arr && $today < $arr) {
        $d = (int)round(($arr - $today) / 86400);
        $stayNote = $d === 1 ? 'Arriving tomorrow' : "Arriving in {$d} days";
    } elseif ($arr && $dep && $today <= $dep) {
        $total = max(1, (int)round(($dep - $arr) / 86400) + 1);
        $day   = min($total, (int)round(($today - $arr) / 86400) + 1);
        $stayNote = "Day {$day} of {$total}";
        $stayPct  = (int)round($day / $total * 100);
    } elseif ($dep && $today > $dep) {
        $stayNote = 'Stay completed';
        $stayPct  = 100;
    }
}

/* Post-program items: how many are already sent */
$itemRows = [];
$itemDone = 0;
foreach ($items as $key => $def) {
    [$sKey, $sLabel] = ppItemStatus($subs[$key] ?? [], $open);
    $itemRows[] = [$def['label'], $sKey, $sLabel];
    if (!in_array($sKey, ['missing', 'attention'], true)) $itemDone++;
}
$itemTotal = count($itemRows);
?>
<link rel="stylesheet" href="../asset/css/user/user_workflow.css">
<link rel="stylesheet" href="../asset/css/user/user_inbound_home.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_inbound_home.css') ?>">

<div class="ib-page">
    <header class="ib-head">
        <div class="ib-head-copy">
            <div class="ib-tile" aria-hidden="true"><i class="fa-solid fa-earth-asia"></i></div>
            <div>
                <h2><?= h($greet) ?>, <?= h($user['first_name'] ?? 'participant') ?>!</h2>
                <p>Welcome to Pangasinan State University. Your program and post-program requirements are here.</p>
            </div>
        </div>
        <div class="ib-pills">
            <?php if ($rec): ?>
                <span class="ib-pill"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h($stateLabels[$rec['portal_status']][0] ?? 'At PSU') ?></span>
            <?php endif; ?>
            <span class="ib-pill"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= h(date('l, M j')) ?></span>
        </div>
    </header>

    <?php if (!$rec): ?>
        <section class="ib-card ib-empty">
            <div class="ib-tile" aria-hidden="true"><i class="fa-solid fa-user-clock"></i></div>
            <h4>Your participant record is not ready yet</h4>
            <p>The Internationalization Office has not linked your portal account to your participant record yet. Please contact the office.</p>
        </section>
    <?php else:
        [$stLabel, $stTone] = $stateLabels[$rec['portal_status']] ?? $stateLabels['ongoing'];
    ?>
        <div class="ib-grid">
            <div class="ib-col">
                <section class="ib-card" id="my-progress">
                    <h3><i class="fa-solid fa-building-columns" aria-hidden="true"></i> Your PSU program</h3>

                    <?php if ($stayNote !== ''): ?>
                        <div class="ib-stay">
                            <div class="ib-stay-top"><?= h($stayNote) ?>
                                <span><?= h($fmt($rec['arrival_date'])) ?> – <?= h($fmt($rec['departure_date'])) ?></span>
                            </div>
                            <?php if ($stayPct !== null): ?>
                                <div class="ib-bar" role="progressbar" aria-valuenow="<?= $stayPct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Stay progress"><span style="width: <?= $stayPct ?>%"></span></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <dl class="ib-facts">
                        <div><dt>Program</dt><dd><?= h($rec['program_name'] ?: 'To be assigned by the office') ?></dd></div>
                        <div><dt>Status</dt><dd><span class="wf-chip <?= h($stTone) ?>"><?= h($stLabel) ?></span></dd></div>
                        <div><dt>Arrival</dt><dd><?= h($fmt($rec['arrival_date'])) ?></dd></div>
                        <div><dt>Departure</dt><dd><?= h($fmt($rec['departure_date'])) ?></dd></div>
                        <div><dt>Home institution</dt><dd><?= h(($rec['home_institution'] ?? '') ?: (($rec['institution'] ?? '') ?: '—')) ?></dd></div>
                        <div><dt>Country</dt><dd><?= h(($rec['country_name'] ?? '') ?: '—') ?></dd></div>
                        <div><dt>Participant type</dt><dd><?= h(ucwords(str_replace(['-', '_'], ' ', strtolower((string)($rec['participant_type'] ?? ''))))) ?: '—' ?></dd></div>
                    </dl>
                    <?php if (trim((string)($rec['program_description'] ?? '')) !== ''): ?>
                        <p class="ib-note"><?= nl2br(h($rec['program_description'])) ?></p>
                    <?php endif; ?>
                    <p class="ib-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                        If any of these details are wrong, please contact the Internationalization Office. They manage your record.</p>
                </section>
            </div>

            <div class="ib-col ib-side">
                <section class="ib-card" id="action-needed">
                    <h3><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> To submit
                        <?php if ($itemTotal): ?><small><?= $itemDone ?> of <?= $itemTotal ?> sent</small><?php endif; ?>
                    </h3>
                    <ul class="ib-todo" data-page-size="5" data-noun="item">
                        <?php foreach ($itemRows as [$label, $sKey, $sLabel]): ?>
                            <li><strong><?= h($label) ?></strong><span class="wf-chip <?= h($sKey) ?>"><?= h($sLabel) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="ib-pager" hidden></div>
                    <?php if (!$open && $closedReason !== ''): ?>
                        <p class="ib-note" style="margin:0 0 14px;"><i class="fa-regular fa-clock" aria-hidden="true"></i> <?= h($closedReason) ?></p>
                    <?php endif; ?>
                    <a class="ib-btn" href="?page=post_program"><i class="fa-solid fa-upload" aria-hidden="true"></i> Go to Post-program</a>
                </section>

                <section class="ib-card">
                    <h3><i class="fa-regular fa-bell" aria-hidden="true"></i> New notifications
                        <?php if ($unread): ?><small><?= count($unread) ?> unread</small><?php endif; ?>
                    </h3>
                    <?php if ($unread): ?>
                        <ul class="ib-notifs" data-page-size="4" data-noun="notification">
                            <?php foreach ($unread as $n): ?>
                                <li><a href="?page=notifications<?= !empty($n['link']) ? '&open=' . (int)$n['id'] : '' ?>">
                                    <strong><?= h($n['title'] ?? 'Notification') ?></strong>
                                    <small><?= h(mb_strimwidth((string)($n['message'] ?? ''), 0, 120, '...')) ?></small>
                                </a></li>
                            <?php endforeach; ?>
                        </ul>
                        <div class="ib-pager" hidden></div>
                    <?php else: ?>
                        <p class="ib-quiet"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> You're all caught up.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    <?php endif; ?>
</div>

<script src="../asset/js/user/user_inbound_home.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/user_inbound_home.js') ?>"></script>