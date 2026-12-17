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
$st = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? AND is_read = 0 AND type <> 'system' ORDER BY created_at DESC, id DESC LIMIT 100");
$st->execute([(int)$userId]);
$unread = $st->fetchAll(PDO::FETCH_ASSOC);
?>
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<style>
    .ib-hero {
        position: relative; isolation: isolate; overflow: hidden;
        display: flex; align-items: center; justify-content: space-between; gap: 28px;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, #0c1f4a 0%, #12296b 55%, #1d3f93 120%) !important;
        color: #fff !important;
        border: 1px solid rgba(255, 255, 255, .08);
        border-radius: 18px; padding: 34px 36px 38px; margin-bottom: 26px;
        box-shadow: 0 22px 50px -22px rgba(12, 31, 74, .55);
    }
    .ib-hero::before {
        content: ""; position: absolute; z-index: -1; width: 220px; height: 220px;
        right: 7%; top: -150px; border-radius: 50%;
        border: 35px solid rgba(255, 255, 255, .035);
    }
    .ib-hero::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, #f0b429 0%, #f6cf6b 48%, #c49320 100%); }
    .ib-hero-copy { display: flex; align-items: center; gap: 22px; min-width: 0; }
    .ib-hero-icon {
        flex-shrink: 0; width: 56px; height: 56px; border-radius: 50%;
        display: flex; align-items: center; justify-content: center; font-size: 1.4rem;
        background: #f0b429; color: #0c1f4a;
        box-shadow: 0 0 0 6px rgba(240, 180, 41, .18), 0 10px 22px -8px rgba(240, 180, 41, .7);
    }
    .ib-hero-text { min-width: 0; }
    .ib-eyebrow {
        display: inline-block; margin-bottom: 8px; padding: 4px 12px; border-radius: 999px;
        background: rgba(240, 180, 41, .16); border: 1px solid rgba(240, 180, 41, .4);
        color: #f6cf6b !important; font-size: .74rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
    }
    .ib-hero h2 { margin: 0 0 7px; font-family: var(--font-heading); font-size: clamp(1.35rem, 2.2vw, 1.75rem); line-height: 1.25; color: #fff !important; }
    .ib-hero h2 em { font-style: normal; color: #f0b429; }
    .ib-hero p { margin: 0; color: rgba(255, 255, 255, .82) !important; max-width: 62ch; line-height: 1.6; }
    .ib-hero-badge {
        flex-shrink: 0; display: flex; flex-direction: column; align-items: center; justify-content: center;
        min-width: 118px; min-height: 118px; padding: 16px;
        border: 1px solid rgba(255, 255, 255, .18); border-radius: 16px;
        background: rgba(255, 255, 255, .09); backdrop-filter: blur(8px);
    }
    .ib-hero-badge i { color: #f0b429; font-size: 1.35rem; margin-bottom: 8px; }
    .ib-hero-badge strong { color: #fff; font-family: var(--font-heading); font-size: .95rem; text-align: center; }
    .ib-hero-badge span { color: rgba(255,255,255,.68); font-size: .72rem; margin-top: 3px; text-align: center; }

    .ib-grid { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(280px, .75fr); gap: 24px; align-items: start; }
    .ib-main-column, .ib-side-column { display: grid; gap: 24px; min-width: 0; }
    .ib-card {
        background: var(--white); border: 1px solid var(--border-light); border-top: 4px solid #f0b429;
        border-radius: 14px; padding: 22px 24px;
        box-shadow: 0 14px 34px -24px rgba(12, 31, 74, .38);
        transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
    }
    .ib-card:hover { border-color: rgba(240, 180, 41, .55); box-shadow: 0 18px 38px -26px rgba(12, 31, 74, .5); }
    .ib-card h3 { margin: 0 0 16px; font-family: var(--font-heading); font-size: 1.08rem; color: var(--psu-navy); display: flex; gap: 10px; align-items: center; }
    /* Heading icons: navy-to-blue circle with a gold icon */
    .ib-card h3 i {
        width: 34px; height: 34px; border-radius: 50%; flex-shrink: 0;
        display: inline-flex; align-items: center; justify-content: center; font-size: .85rem;
        background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #f0b429;
        box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }
    .ib-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin: 0; }
    .ib-facts div { background: #f6f8fc; border: 1px solid #edf0f6; border-radius: 10px; padding: 13px 14px; transition: border-color .18s ease, background .18s ease; }
    .ib-facts div:hover { border-color: rgba(29,63,147,.18); background: #f1f5fc; }
    .ib-facts dt { font-size: .68rem; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; color: var(--text-muted); }
    .ib-facts dd { margin: 2px 0 0; font-weight: 700; color: var(--psu-navy); font-size: .92rem; overflow-wrap: anywhere; }
    .ib-note { margin-top: 14px; font-size: .86rem; color: var(--text-muted); background: #f6f8fc; border: 1px solid #edf0f6; border-radius: 10px; padding: 11px 14px; line-height: 1.55; }
    .ib-note i { color: #1d3f93; margin-right: 4px; }
    .ib-todo { list-style: none; padding: 0; margin: 0 0 18px; display: grid; gap: 8px; }
    .ib-todo li { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; font-size: .88rem; border: 1px solid #edf0f6; background: #f8f9fc; border-radius: 10px; padding: 10px 12px; }
    .ib-todo li:last-child { border-bottom: 0; }
    .ib-todo strong { color: var(--psu-navy); }
    .ib-todo .wf-chip { border-radius: 999px; padding: 5px 9px; }
    .wf-chip.submitted { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .wf-chip.attention { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .wf-chip.missing   { background: var(--bg-main); color: var(--text-muted); border-color: var(--border-light); }
    .ib-card .btn-gold {
        display: inline-flex; width: 100%; justify-content: center; align-items: center; gap: 8px; padding: 12px 18px; border-radius: 10px;
        background: #f0b429; color: #0c1f4a; font-family: var(--font-heading); font-weight: 700; font-size: .9rem;
        box-shadow: 0 10px 24px -8px rgba(240, 180, 41, .7); transition: var(--transition);
    }
    .ib-card .btn-gold:hover { background: #f6cf6b; transform: translateY(-1px); }
    .ib-notifs { list-style: none; padding: 0; margin: 0; display: grid; gap: 10px; }
    .ib-notifs a { display: block; text-decoration: none; color: inherit; background: #f6f8fc; border-left: 3px solid #1d3f93; border-radius: 10px; padding: 11px 12px; transition: var(--transition); }
    .ib-notifs a:hover { border-left-color: #f0b429; background: #eef2fb; }
    .ib-notifs strong { display: block; color: var(--psu-navy); font-size: .88rem; }
    .ib-notifs small { color: var(--text-muted); font-size: .8rem; }
    /* Paging bar: same look as User Management */
    .ib-pager { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;
        margin-top: 12px; padding-top: 12px; border-top: 1px solid #edf0f6; }
    .ib-pager[hidden] { display: none; }
    .ib-pager-info { font-size: .78rem; color: var(--text-muted); }
    .ib-pager-pages { display: flex; align-items: center; gap: 4px; }
    .ib-pager-pages button {
        min-width: 30px; height: 30px; padding: 0 6px; border-radius: 8px; border: 1px solid transparent;
        background: transparent; color: #475569; font: inherit; font-size: .8rem; font-weight: 600; cursor: pointer;
        display: inline-flex; align-items: center; justify-content: center; transition: background .15s, color .15s;
    }
    .ib-pager-pages button:hover:not(:disabled):not(.active) { background: #eef2fb; color: #1d3f93; border-color: #e2e8f0; }
    .ib-pager-pages button.active { background: linear-gradient(135deg, #2f62c9, #1d3f93); color: #fff; }
    .ib-pager-pages button.arrow { border-color: #e2e8f0; background: #fff; }
    .ib-pager-pages button:disabled { opacity: .35; cursor: not-allowed; }
    .ib-empty-card { border: 1px dashed #cbd5e1; border-top: 4px solid #f0b429; background: #f8fafc; }
    @media (max-width: 980px) {
        .ib-grid { grid-template-columns: 1fr; }
        .ib-side-column { grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; }
    }
    @media (max-width: 700px) {
        .ib-hero { padding: 24px 22px 28px; align-items: flex-start; }
        .ib-hero-copy { align-items: flex-start; }
        .ib-hero-badge { display: none; }
        .ib-facts { grid-template-columns: 1fr; }
        .ib-side-column { grid-template-columns: 1fr; }
    }
    @media (max-width: 480px) {
        .ib-hero-copy { flex-direction: column; gap: 14px; }
        .ib-hero-icon { width: 48px; height: 48px; }
        .ib-card { padding: 18px 16px; }
        .ib-todo li { align-items: flex-start; }
    }
</style>

<div class="ib-hero">
    <div class="ib-hero-copy">
        <div class="ib-hero-icon" aria-hidden="true"><i class="fa-solid fa-earth-asia"></i></div>
        <div class="ib-hero-text">
            <span class="ib-eyebrow">Inbound participant</span>
            <h2>Welcome to <em>Pangasinan State University</em>, <?= h($user['first_name'] ?? 'participant') ?>!</h2>
            <p>Your PSU mobility details and post-program requirements are organized here.</p>
        </div>
    </div>
    <?php if ($rec): ?>
        <div class="ib-hero-badge" aria-label="Participant status">
            <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
            <strong><?= h($stateLabels[$rec['portal_status']][0] ?? 'At PSU') ?></strong>
            <span>Current status</span>
        </div>
    <?php endif; ?>
</div>

<?php if (!$rec): ?>
    <div class="empty-state ib-empty-card">
        <div class="empty-icon"><i class="fa-solid fa-user-clock" aria-hidden="true"></i></div>
        <h4>Your participant record is not ready yet</h4>
        <p>The Internationalization Office has not linked your portal account to your participant record yet. Please contact the office.</p>
    </div>
<?php else:
    [$stLabel, $stTone] = $stateLabels[$rec['portal_status']] ?? $stateLabels['ongoing'];
?>
    <div class="ib-grid">
        <div class="ib-main-column">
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
        </div>

        <div class="ib-side-column">
            <section class="ib-card" id="action-needed">
                <h3><i class="fa-solid fa-flag-checkered"></i> To submit</h3>
                <ul class="ib-todo" data-page-size="5" data-noun="item">
                    <?php foreach ($items as $key => $def):
                        [$sKey, $sLabel] = ppItemStatus($subs[$key], $open);
                    ?>
                        <li><strong><?= h($def['label']) ?></strong><span class="wf-chip <?= h($sKey) ?>"><?= h($sLabel) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <div class="ib-pager" hidden></div>
                <?php if (!$open): ?>
                    <p class="ib-note" style="margin-top:0;"><?= h($closedReason) ?></p>
                <?php endif; ?>
                <a class="btn-gold" href="?page=post_program"><i class="fa-solid fa-upload"></i> Go to Post-program</a>
            </section>

            <section class="ib-card">
                <h3><i class="fa-regular fa-bell"></i> New notifications<?= $unread ? ' <small style="font-weight:600;color:var(--text-muted);font-size:.8rem;">(' . count($unread) . ')</small>' : '' ?></h3>
                <?php if ($unread): ?>
                    <ul class="ib-notifs" data-page-size="4" data-noun="notification">
                        <?php foreach ($unread as $n): ?>
                            <li><a href="?page=notifications<?= !empty($n['link']) ? '&open=' . (int)$n['id'] : '' ?>">
                                <strong><?= h($n['title']) ?></strong>
                                <small><?= h(mb_strimwidth((string)$n['message'], 0, 120, '...')) ?></small>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="ib-pager" hidden></div>
                <?php else: ?>
                    <p class="muted-note">You're all caught up.</p>
                <?php endif; ?>
            </section>
        </div>
    </div>
<?php endif; ?>

<script>
/* Paging for the lists on this page (same bar as User Management). Pages appear only when a list is longer than its page size. */
(function () {
    document.querySelectorAll('ul[data-page-size]').forEach(function (list) {
        var size  = parseInt(list.dataset.pageSize, 10) || 5;
        var noun  = list.dataset.noun || 'item';
        var items = Array.prototype.slice.call(list.children);
        var bar   = list.nextElementSibling && list.nextElementSibling.classList.contains('ib-pager') ? list.nextElementSibling : null;
        if (!bar || items.length <= size) return;            // short list: no paging needed

        var total = Math.ceil(items.length / size);
        var page  = 1;
        bar.hidden = false;
        bar.innerHTML = '<span class="ib-pager-info"></span><div class="ib-pager-pages" role="navigation" aria-label="' + noun + ' pages"></div>';
        var info  = bar.querySelector('.ib-pager-info');
        var pages = bar.querySelector('.ib-pager-pages');

        function button(html, target, opts) {
            var b = document.createElement('button');
            b.type = 'button';
            b.innerHTML = html;
            if (opts.arrow) b.classList.add('arrow');
            if (opts.active) { b.classList.add('active'); b.setAttribute('aria-current', 'page'); }
            if (opts.label) b.setAttribute('aria-label', opts.label);
            if (opts.disabled) b.disabled = true;
            else b.addEventListener('click', function () { page = target; render(); });
            pages.appendChild(b);
        }

        function render() {
            var first = (page - 1) * size;
            items.forEach(function (li, i) { li.style.display = (i >= first && i < first + size) ? '' : 'none'; });
            var shown = Math.min(size, items.length - first);
            info.textContent = 'Showing ' + shown + ' of ' + items.length + ' ' + noun + (items.length === 1 ? '' : 's');
            pages.innerHTML = '';
            button('<i class="fa fa-angle-left"></i>', page - 1, { arrow: true, label: 'Previous page', disabled: page <= 1 });
            for (var i = 1; i <= total; i++) button(String(i), i, { active: i === page, label: 'Page ' + i });
            button('<i class="fa fa-angle-right"></i>', page + 1, { arrow: true, label: 'Next page', disabled: page >= total });
        }
        render();
    });
})();
</script>