<?php
/**
 * user/inbound_home.php: home page for inbound (foreign) participants.
 *
 * Inbound participants do not pre-register. The Internationalization Office added them
 * and assigned their PSU program, so this page shows that program and stay, and what
 * they still need to submit (post-program narrative report, evaluation, documentation).
 *
 * Loaded by user/dashboard.php instead of home.php when users.account_type = 'Inbound'.
 */
if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=home');
    exit;
}
require_once __DIR__ . '/../config/inbound.php';
require_once __DIR__ . '/../config/post_program.php';

$rec   = inboundRecordForUser($pdo, (int)$userId);
$fmt   = static fn($d) => $d ? date('M d, Y', strtotime((string)$d)) : 'To be confirmed';
$items = ppItems(true);
$subs  = ($rec && ppReady($pdo)) ? ppSubmissions($pdo, (int)$rec['id'], (int)$userId, true) : array_fill_keys(array_keys($items), []);
[$open, $closedReason] = $rec ? inboundOpenState($rec) : [false, ''];

$stateLabels = [
    'upcoming'  => ['Arriving soon', 'pending'],
    'ongoing'   => ['At PSU now', 'approved'],
    'completed' => ['Stay completed', 'approved'],
];

$unread = [];
$st = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? AND is_read = 0 AND type <> 'system' ORDER BY created_at DESC, id DESC LIMIT 4");
$st->execute([(int)$userId]);
$unread = $st->fetchAll(PDO::FETCH_ASSOC);
?>
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<style>
    .ib-hero { background: linear-gradient(135deg, var(--psu-navy) 0%, #13325c 100%); color: #fff; border-radius: var(--radius-lg); padding: 28px 32px; margin-bottom: 24px; }
    .ib-hero h2 { margin: 0 0 6px; font-family: var(--font-heading); font-size: 1.5rem; color: #fff; }
    .ib-hero p { margin: 0; opacity: .85; }
    .ib-grid { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 24px; }
    .ib-card { background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius); padding: 22px 24px; }
    .ib-card h3 { margin: 0 0 14px; font-family: var(--font-heading); font-size: 1.1rem; color: var(--psu-navy); display: flex; gap: 10px; align-items: center; }
    .ib-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin: 0; }
    .ib-facts div { background: var(--bg-main); border-radius: var(--radius-sm); padding: 10px 12px; }
    .ib-facts dt { font-size: .68rem; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; color: var(--text-light); }
    .ib-facts dd { margin: 2px 0 0; font-weight: 700; color: var(--psu-navy); font-size: .92rem; overflow-wrap: anywhere; }
    .ib-note { margin-top: 14px; font-size: .86rem; color: var(--text-muted); background: var(--bg-main); border-radius: var(--radius-sm); padding: 10px 14px; }
    .ib-todo { list-style: none; padding: 0; margin: 0 0 14px; display: grid; gap: 10px; }
    .ib-todo li { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; font-size: .9rem; border-bottom: 1px solid var(--border-light); padding-bottom: 10px; }
    .ib-todo li:last-child { border-bottom: 0; }
    .ib-todo strong { color: var(--psu-navy); }
    .wf-chip.submitted { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .wf-chip.attention { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .wf-chip.missing   { background: var(--bg-main); color: var(--text-muted); border-color: var(--border-light); }
    .ib-notifs { list-style: none; padding: 0; margin: 0; display: grid; gap: 10px; }
    .ib-notifs a { display: block; text-decoration: none; color: inherit; background: var(--bg-main); border-radius: var(--radius-sm); padding: 10px 12px; }
    .ib-notifs strong { display: block; color: var(--psu-navy); font-size: .88rem; }
    .ib-notifs small { color: var(--text-muted); font-size: .8rem; }
    @media (max-width: 900px) { .ib-grid { grid-template-columns: 1fr; } .ib-facts { grid-template-columns: 1fr; } }
</style>

<div class="ib-hero">
    <h2>Welcome to Pangasinan State University, <?= h($user['first_name'] ?? 'participant') ?>!</h2>
    <p>You are registered as an inbound participant. The Internationalization Office enrolled you in your PSU program, so there is no application to submit.</p>
</div>

<?php if (!$rec): ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-solid fa-user-clock" aria-hidden="true"></i></div>
        <h4>Your participant record is not ready yet</h4>
        <p>The Internationalization Office has not linked your portal account to your participant record yet. Please contact the office.</p>
    </div>
<?php else:
    [$stLabel, $stTone] = $stateLabels[$rec['portal_status']] ?? $stateLabels['ongoing'];
?>
    <div class="ib-grid">
        <section class="ib-card" id="my-progress">
            <h3><i class="fa-solid fa-building-columns"></i> Your PSU program</h3>
            <dl class="ib-facts">
                <div><dt>Program</dt><dd><?= h($rec['program_name'] ?: 'To be assigned by the office') ?></dd></div>
                <div><dt>Status</dt><dd><span class="wf-chip <?= h($stTone) ?>"><?= h($stLabel) ?></span></dd></div>
                <div><dt>Arrival</dt><dd><?= h($fmt($rec['arrival_date'])) ?></dd></div>
                <div><dt>Departure</dt><dd><?= h($fmt($rec['departure_date'])) ?></dd></div>
                <div><dt>Home institution</dt><dd><?= h(($rec['home_institution'] ?? '') ?: ($rec['institution'] ?? '—')) ?></dd></div>
                <div><dt>Country</dt><dd><?= h(($rec['country_name'] ?? '') ?: '—') ?></dd></div>
                <div><dt>Participant type</dt><dd><?= h(ucwords(str_replace('-', ' ', strtolower((string)$rec['participant_type'])))) ?></dd></div>
            </dl>
            <?php if (trim((string)($rec['program_description'] ?? '')) !== ''): ?>
                <p class="ib-note"><?= nl2br(h($rec['program_description'])) ?></p>
            <?php endif; ?>
            <p class="ib-note"><i class="fa-solid fa-circle-info"></i>
                If any of these details are wrong, please contact the Internationalization Office. They manage your record.</p>
        </section>

        <div style="display:grid; gap:24px; align-content:start;">
            <section class="ib-card" id="action-needed">
                <h3><i class="fa-solid fa-flag-checkered"></i> To submit</h3>
                <ul class="ib-todo">
                    <?php foreach ($items as $key => $def):
                        [$sKey, $sLabel] = ppItemStatus($subs[$key], $open);
                    ?>
                        <li><strong><?= h($def['label']) ?></strong><span class="wf-chip <?= h($sKey) ?>"><?= h($sLabel) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!$open): ?>
                    <p class="ib-note" style="margin-top:0;"><?= h($closedReason) ?></p>
                <?php endif; ?>
                <a class="btn-gold" href="?page=post_program"><i class="fa-solid fa-upload"></i> Go to Post-program</a>
            </section>

            <section class="ib-card">
                <h3><i class="fa-regular fa-bell"></i> New notifications</h3>
                <?php if ($unread): ?>
                    <ul class="ib-notifs">
                        <?php foreach ($unread as $n): ?>
                            <li><a href="?page=notifications<?= !empty($n['link']) ? '&open=' . (int)$n['id'] : '' ?>">
                                <strong><?= h($n['title']) ?></strong>
                                <small><?= h(mb_strimwidth((string)$n['message'], 0, 120, '...')) ?></small>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="muted-note">You're all caught up.</p>
                <?php endif; ?>
            </section>
        </div>
    </div>
<?php endif; ?>
