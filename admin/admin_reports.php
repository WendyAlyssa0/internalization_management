<?php
/**
 * admin/admin_reports.php: the Reports page (admin_dashboard.php?page=reports).
 * Choose a report: it opens on the page. Campus, school year, direction and group change what is inside.
 * The files are made by admin/admin_report_download.php, the numbers by admin/admin_report_data.php.
 */
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/admin_report_data.php';

if (!function_exists('h')) {
    function h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
}
if (!canDownloadReports()) {
    http_response_code(403);
    echo '<div class="tp mk"><div class="k-card"><p class="k-none">Your role cannot open the reports.</p></div></div>';
    return;
}

$pdo      = db();
$filters  = reportFilters($_GET);
$campuses = reportCampuses($pdo);
if (adminCampusId() > 0) $campuses = array_intersect_key($campuses, [adminCampusId() => 1]);
$years = array_unique(array_filter(array_merge([reportYear(date('Y-m-d'))], array_column(reportPeople($pdo, ['campus' => $filters['campus'], 'year' => '', 'dir' => '', 'group' => '']), 'year'))));
if ($filters['year'] !== '') $years[] = $filters['year'];
$years = array_unique($years);
rsort($years);

$boxes = [
    ['campus', 'Campus', (adminCampusId() > 0 ? [] : [0 => 'All campuses']) + $campuses],
    ['year', 'School year', ['' => 'All years'] + array_combine($years, $years)],
    ['dir', 'Direction', ['' => 'All directions', 'Outbound' => 'Outbound', 'Inbound' => 'Inbound']],
    ['group', 'Group', ['' => 'All groups', 'Student' => 'Students', 'Faculty' => 'Faculty', 'Non-teaching' => 'Non-teaching']],
];
$list = reportList();
$type = is_string($_GET['type'] ?? null) && isset($list[$_GET['type']]) ? $_GET['type'] : array_key_first($list);
$counts = [];
foreach ($list as $key => $_) $counts[$key] = reportCount($pdo, $key, $filters);
[$title, $inside] = $list[$type];
$n = $counts[$type];

$file = static fn(string $as): string => 'admin_report_download.php?' . http_build_query(['type' => $type, 'as' => $as] + array_filter($filters));
$open = static fn(string $key, int $part = 0): string => '?' . http_build_query(['page' => 'reports', 'type' => $key] + ($part ? ['part' => $part] : []) + array_filter($filters));
$chosen = array_filter(adminCampusId() > 0 ? array_diff_key($filters, ['campus' => 1]) : $filters);

/* ---------- What the page shows of the report. The file has everything. ---------- */
const REPORT_ROWS = 8;
$tables = [];
if ($type === 'pictures') {
    $from = ['activity_monitoring' => 'Weekly reports', 'activity_reports' => 'Weekly reports', 'activity_report_photos' => 'Weekly reports', 'activity_photos' => 'Weekly reports',
             'post_program_submissions' => 'Post-program files', 'documents' => 'Documents', 'announcements' => 'Announcements'];
    $sum = [];
    foreach (reportPictures($pdo, $filters) as $table) { $name = $from[$table] ?? 'Other'; $sum[$name] = ($sum[$name] ?? 0) + 1; }
    arsort($sum);
    $tables[] = ['Where the photos come from', ['From', 'Total'], array_map(static fn($k, $v) => [$k, $v], array_keys($sum), $sum)];
} elseif ($n > 0) {
    $tables = reportGet($pdo, $type, $filters)['tables'];
}
/* wide tables: only these columns on the page */
$few = [
    'participants' => ['Name', 'Group', 'Campus', 'Direction', 'Program', 'Status'],
    'programs'     => ['Program', 'For', 'Country', 'Starts', 'Applicants', 'Approved'],
    'narrative'    => ['Name', 'Program', 'Week', 'Date', 'Progress', 'Status'],
];
/* ---------- The graphs: admin/admin_report_graphs.php. A list of totals (By country...) is a graph, so it needs no table here. ---------- */
require_once __DIR__ . '/admin_report_graphs.php';
$graphs = $n > 0 ? reportGraphs($pdo, $type, $filters, $tables) : [];
$tables = array_values(array_filter($tables, static fn($t) => count($t[1]) > 2 || $t[0] === 'Overview'));
$parts  = array_merge($graphs ? ['Graph'] : [], count($tables) === 1 ? ['Table'] : array_column($tables, 0));
$part   = max(0, min(count($parts) - 1, (int)($_GET['part'] ?? 0)));
$isGraph = $graphs && $part === 0;
$table  = $isGraph ? null : ($tables[$part - ($graphs ? 1 : 0)] ?? null);
$tone = ['approved' => 'is-ok', 'completed' => 'is-ok', 'open' => 'is-ok', 'active' => 'is-ok', 'valid' => 'is-ok', 'coming' => 'is-info', 'at psu' => 'is-info', 'traveling' => 'is-info', 'rejected' => 'is-bad', 'not approved' => 'is-bad', 'expired' => 'is-bad', 'delayed' => 'is-bad'];
?>
<div class="tp mk">
    <?= adminHead(['Reports', 'and monitoring'], 'Choose a report to see it here, then download the file.') ?>

    <div class="r-pick">
        <form method="GET" class="k-filters">
            <input type="hidden" name="page" value="reports">
            <label class="u-bx r-which"><span>Report</span><select name="type" data-send>
                <?php foreach ($list as $key => [$name]): ?><option value="<?= h($key) ?>"<?= $key === $type ? ' selected' : '' ?>><?= h($name) ?> (<?= number_format($counts[$key]) ?>)</option><?php endforeach; ?>
            </select></label>
            <?php foreach ($boxes as [$name, $label, $options]): ?>
            <label class="u-bx"><span><?= $label ?></span><select name="<?= $name ?>" data-send>
                <?php foreach ($options as $value => $text): ?><option value="<?= h($value) ?>"<?= (string)$filters[$name] === (string)$value ? ' selected' : '' ?>><?= h($text) ?></option><?php endforeach; ?>
            </select></label>
            <?php endforeach; ?>
        </form>
    </div>

    <div class="r-two">
        <nav class="k-card r-list" aria-label="Reports">
            <?php foreach ($list as $key => [$name, , $icon]): ?>
            <a href="<?= h($open($key)) ?>"<?= $key === $type ? ' class="is-on" aria-current="page"' : '' ?>><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><span><?= h($name) ?></span><b><?= number_format($counts[$key]) ?></b></a>
            <?php endforeach; ?>
        </nav>

        <section class="k-card r-view" aria-labelledby="reportTitle">
            <header>
                <div><h3 id="reportTitle"><?= h($title) ?></h3><small><?= h($type === 'partners' ? $inside . '. All years' : reportFilterText($pdo, $filters)) ?><?php if ($chosen && $type !== 'partners'): ?> <a href="<?= h('?page=reports&type=' . $type) ?>">Clear</a><?php endif; ?></small></div>
                <?php if ($n > 0): ?>
                <div class="r-files">
                    <?php if ($type === 'pictures'): ?><a class="u-btn is-small is-line" href="<?= h($file('zip')) ?>" aria-label="Download <?= h($title) ?> as a ZIP file"><i class="fa-solid fa-download" aria-hidden="true"></i> ZIP</a>
                    <?php else: ?><a class="u-btn is-small is-line" href="<?= h($file('pdf')) ?>" target="_blank" rel="noopener" aria-label="<?= h($title) ?> as PDF"><i class="fa-solid fa-file-pdf" aria-hidden="true"></i> PDF</a>
                    <a class="u-btn is-small is-line" href="<?= h($file('excel')) ?>" aria-label="Download <?= h($title) ?> as Excel"><i class="fa-solid fa-file-excel" aria-hidden="true"></i> Excel</a><?php endif; ?>
                </div>
                <?php endif; ?>
            </header>
            <?php if (count($parts) > 1): ?>
            <nav class="r-parts" aria-label="Parts of this report">
                <?php foreach ($parts as $k => $heading): ?><a href="<?= h($open($type, $k)) ?>"<?= $k === $part ? ' class="is-on" aria-current="true"' : '' ?>><?php if ($heading === 'Graph' || $heading === 'Table'): ?><i class="fa-solid <?= $heading === 'Graph' ? 'fa-chart-column' : 'fa-table' ?>" aria-hidden="true"></i> <?php endif; ?><?= h($heading) ?></a><?php endforeach; ?>
            </nav>
            <?php endif; ?>

            <?php if ($isGraph): ?>
            <div class="g-two"><?= implode('', $graphs) ?></div>
            <?php elseif (!$table || !$table[2]): ?>
            <p class="r-none"><i class="fa-regular fa-folder-open" aria-hidden="true"></i><b>Nothing here yet</b><span><?= $chosen ? 'Try another campus, year, direction or group.' : h($inside) . ' will show here.' ?></span></p>
            <?php else:
                [$heading, $columns, $rows] = $table;
                $keep = isset($few[$type]) ? array_keys(array_intersect($columns, $few[$type])) : array_keys($columns);
                $shown = array_slice($rows, 0, REPORT_ROWS);
                if ($heading === 'Overview'): ?>
            <div class="r-nums"><?php foreach ($rows as [$name, $v]): ?><p><b><?= h($v) ?></b><span><?= h($name) ?></span></p><?php endforeach; ?></div>
                <?php else: ?>
            <table class="r-table">
                <thead><tr><?php foreach ($keep as $k): ?><th<?= is_int($rows[0][$k]) ? ' class="is-n"' : '' ?>><?= h($columns[$k]) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($shown as $row): ?><tr><?php foreach ($keep as $k): $v = $row[$k]; ?><td data-l="<?= h($columns[$k]) ?>"<?= is_int($v) ? ' class="is-n' . ($v === 0 ? ' is-zero' : '') . '"' : '' ?>><?= in_array($columns[$k], ['Status', 'State'], true) && $v !== '' ? '<span class="r-tag ' . ($tone[strtolower((string)$v)] ?? '') . '">' . h($v) . '</span>' : ($v === '' || $v === null ? '<i class="r-dash">None</i>' : h($v)) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
                </tbody>
            </table>
                <?php endif; ?>
            <?php $moreRows = count($rows) > REPORT_ROWS && $heading !== 'Overview'; $moreColumns = count($keep) < count($columns); ?>
            <?php if ($moreRows || $moreColumns): ?><p class="r-more"><?= $moreRows ? 'Showing ' . REPORT_ROWS . ' of ' . number_format(count($rows)) . '. Download to see all.' : 'The PDF and Excel files have more details.' ?></p><?php endif; ?>
            <?php endif; ?>
        </section>
    </div>
</div>
