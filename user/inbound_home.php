<?php
/**
 * user/inbound_home.php: home page for inbound (foreign) participants.
 *
 * Inbound participants do not pre-register. The Internationalization Office added them
 * and assigned their PSU program, so this page shows that program and stay, and what
 * they still need to submit (post-program narrative report, evaluation, documentation).
 *
 * Loaded by user/dashboard.php instead of home.php when users.account_type = 'Inbound'.
 * Clean style: white header, one card style, soft icon tiles, solid blue buttons.
 */
if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=home');
    exit;
}
require_once __DIR__ . '/../config/inbound.php';
require_once __DIR__ . '/../config/post_program.php';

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
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<style>
    /* Clean style, same as Home: white cards, soft icon tiles, solid blue buttons */
    html body .ib-page { --ib-navy: #0c1f4a; --ib-blue: #1d3f93; --ib-blue2: #2f62c9; --ib-line: #e3e9f3; --ib-tint: #eef3fb; --ib-muted: #64748b; }
    html body .ib-page, html body .ib-page * { box-sizing: border-box; }
    html body .ib-page .ib-card {
        background: #fff; border: 1px solid var(--ib-line); border-radius: 16px; padding: 22px 24px;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25);
    }

    /* Header */
    html body .ib-page .ib-head { display: flex; align-items: center; justify-content: space-between; gap: 18px; flex-wrap: wrap; margin-bottom: 22px; }
    html body .ib-page .ib-head-copy { display: flex; align-items: center; gap: 16px; min-width: 0; }
    html body .ib-page .ib-tile {
        flex-shrink: 0; width: 48px; height: 48px; border-radius: 14px; display: grid; place-items: center;
        background: var(--ib-tint); color: var(--ib-blue); font-size: 1.15rem;
    }
    html body .ib-page .ib-head h2 { margin: 0 0 4px; font-family: var(--font-heading); font-size: clamp(1.25rem, 2vw, 1.55rem); color: var(--ib-navy); line-height: 1.25; }
    html body .ib-page .ib-head p { margin: 0; color: var(--ib-muted); font-size: .92rem; }
    html body .ib-page .ib-pills { display: flex; gap: 8px; flex-wrap: wrap; }
    html body .ib-page .ib-pill {
        display: inline-flex; align-items: center; gap: 7px; padding: 7px 13px; border-radius: 999px;
        background: #fff; border: 1px solid var(--ib-line); color: var(--ib-navy); font-size: .82rem; font-weight: 600;
    }
    html body .ib-page .ib-pill i { color: var(--ib-blue); }

    /* Layout */
    html body .ib-page .ib-grid { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(280px, .8fr); gap: 22px; align-items: start; }
    html body .ib-page .ib-col { display: grid; gap: 22px; min-width: 0; }
    html body .ib-page .ib-card h3 { margin: 0 0 16px; display: flex; align-items: center; gap: 10px; font-family: var(--font-heading); font-size: 1.05rem; color: var(--ib-navy); }
    html body .ib-page .ib-card h3 i {
        width: 34px; height: 34px; flex-shrink: 0; border-radius: 10px; display: inline-grid; place-items: center;
        background: var(--ib-tint); color: var(--ib-blue); font-size: .85rem;
    }
    html body .ib-page .ib-card h3 small { margin-left: auto; font-weight: 600; font-size: .8rem; color: var(--ib-muted); }

    /* Stay progress */
    html body .ib-page .ib-stay { margin: 0 0 18px; padding: 14px 16px; border-radius: 12px; background: var(--ib-tint); }
    html body .ib-page .ib-stay-top { display: flex; justify-content: space-between; gap: 10px; font-size: .86rem; color: var(--ib-navy); font-weight: 700; }
    html body .ib-page .ib-stay-top span { color: var(--ib-muted); font-weight: 600; }
    html body .ib-page .ib-bar { height: 8px; margin-top: 10px; border-radius: 999px; background: #dbe4f3; overflow: hidden; }
    html body .ib-page .ib-bar > span { display: block; height: 100%; border-radius: 999px; background: var(--ib-blue); }

    /* Program facts */
    html body .ib-page .ib-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin: 0; }
    html body .ib-page .ib-facts div { background: #f8fafd; border: 1px solid #edf1f7; border-radius: 12px; padding: 12px 14px; }
    html body .ib-page .ib-facts dt { font-size: .7rem; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; color: var(--ib-muted); }
    html body .ib-page .ib-facts dd { margin: 3px 0 0; font-weight: 700; color: var(--ib-navy); font-size: .92rem; overflow-wrap: anywhere; }
    html body .ib-page .ib-note { margin: 14px 0 0; font-size: .86rem; color: var(--ib-muted); background: #f8fafd; border: 1px solid #edf1f7; border-radius: 12px; padding: 11px 14px; line-height: 1.55; }
    html body .ib-page .ib-note i { color: var(--ib-blue); margin-right: 4px; }

    /* To submit */
    html body .ib-page .ib-todo { list-style: none; padding: 0; margin: 0 0 16px; display: grid; gap: 8px; }
    html body .ib-page .ib-todo li { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; font-size: .88rem; border: 1px solid #edf1f7; background: #f8fafd; border-radius: 12px; padding: 10px 12px; }
    html body .ib-page .ib-todo strong { color: var(--ib-navy); }
    html body .ib-page .ib-todo .wf-chip { border-radius: 999px; padding: 4px 10px; font-size: .76rem; }
    html body .ib-page .wf-chip.submitted { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    html body .ib-page .wf-chip.attention { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    html body .ib-page .wf-chip.missing   { background: #fff; color: var(--ib-muted); border-color: var(--ib-line); }
    html body .ib-page .ib-btn {
        display: flex; width: 100%; justify-content: center; align-items: center; gap: 8px; padding: 11px 18px; border-radius: 10px;
        background: var(--ib-blue); color: #fff; font-family: var(--font-heading); font-weight: 700; font-size: .9rem; text-decoration: none;
        transition: background .2s;
    }
    html body .ib-page .ib-btn i { color: #f6cf6b; }
    html body .ib-page .ib-btn:hover { background: var(--ib-blue2); color: #fff; }
    html body .ib-page .ib-btn:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

    /* Notifications */
    html body .ib-page .ib-notifs { list-style: none; padding: 0; margin: 0; display: grid; gap: 8px; }
    html body .ib-page .ib-notifs a { display: block; text-decoration: none; color: inherit; background: #f8fafd; border: 1px solid #edf1f7; border-radius: 12px; padding: 10px 12px; transition: background .2s, border-color .2s; }
    html body .ib-page .ib-notifs a:hover { background: var(--ib-tint); border-color: #d3ddef; }
    html body .ib-page .ib-notifs strong { display: block; color: var(--ib-navy); font-size: .88rem; }
    html body .ib-page .ib-notifs small { color: var(--ib-muted); font-size: .8rem; }
    html body .ib-page .ib-quiet { margin: 0; display: flex; align-items: center; gap: 8px; color: var(--ib-muted); font-size: .88rem; }
    html body .ib-page .ib-quiet i { color: #16a34a; }

    /* Paging bar (same as User Management) */
    html body .ib-page .ib-pager { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-top: 12px; padding-top: 12px; border-top: 1px solid #edf1f7; }
    html body .ib-page .ib-pager[hidden] { display: none; }
    html body .ib-page .ib-pager-info { font-size: .78rem; color: var(--ib-muted); }
    html body .ib-page .ib-pager-pages { display: flex; align-items: center; gap: 4px; }
    html body .ib-page .ib-pager-pages button {
        min-width: 30px; height: 30px; padding: 0 6px; border-radius: 8px; border: 1px solid transparent;
        background: transparent; color: #475569; font: inherit; font-size: .8rem; font-weight: 600; cursor: pointer;
        display: inline-flex; align-items: center; justify-content: center;
    }
    html body .ib-page .ib-pager-pages button:hover:not(:disabled):not(.active) { background: var(--ib-tint); color: var(--ib-blue); }
    html body .ib-page .ib-pager-pages button.active { background: var(--ib-blue); color: #fff; }
    html body .ib-page .ib-pager-pages button.arrow { border-color: var(--ib-line); background: #fff; }
    html body .ib-page .ib-pager-pages button:disabled { opacity: .35; cursor: not-allowed; }

    /* Empty record */
    html body .ib-page .ib-empty { text-align: center; padding: 40px 24px; }
    html body .ib-page .ib-empty .ib-tile { margin: 0 auto 14px; width: 60px; height: 60px; font-size: 1.4rem; }
    html body .ib-page .ib-empty h4 { margin: 0 0 6px; font-family: var(--font-heading); color: var(--ib-navy); }
    html body .ib-page .ib-empty p { margin: 0 auto; max-width: 460px; color: var(--ib-muted); }

    @media (max-width: 980px) {
        html body .ib-page .ib-grid { grid-template-columns: 1fr; }
        html body .ib-page .ib-side { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 700px) {
        html body .ib-page .ib-facts, html body .ib-page .ib-side { grid-template-columns: 1fr; }
        html body .ib-page .ib-card { padding: 18px 16px; }
    }
</style>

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

<script>
/* Paging for the lists on this page (same bar as User Management). Pages appear only when a list is longer than its page size. */
(function () {
    document.querySelectorAll('.ib-page ul[data-page-size]').forEach(function (list) {
        var size  = parseInt(list.dataset.pageSize, 10) || 5;
        var noun  = list.dataset.noun || 'item';
        var items = Array.prototype.slice.call(list.children);
        var bar   = list.nextElementSibling && list.nextElementSibling.classList.contains('ib-pager') ? list.nextElementSibling : null;
        if (!bar || items.length <= size) return;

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