<?php
/**
 * admin/report_center.php: the Reports page (dashboard.php?page=reports).
 * Choose the campus, school year, direction and group, then download.
 * The files are made by admin/report_download.php, the numbers by admin/report_data.php.
 */
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/report_data.php';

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
    ['year', 'School year', ['' => 'All school years'] + array_combine($years, $years)],
    ['dir', 'Direction', ['' => 'Inbound and outbound', 'Outbound' => 'Outbound', 'Inbound' => 'Inbound']],
    ['group', 'Group', ['' => 'All groups', 'Student' => 'Students', 'Faculty' => 'Faculty', 'Non-teaching' => 'Non-teaching']],
];
$link = static fn(string $type, string $as): string => 'report_download.php?' . http_build_query(['type' => $type, 'as' => $as] + array_filter($filters));
$chosen = array_filter(adminCampusId() > 0 ? array_diff_key($filters, ['campus' => 1]) : $filters);
?>
<div class="tp mk">
    <?= adminHead(['Reports', 'and monitoring'], 'Choose the campus and year, then download.') ?>

    <div class="k-card u-table k-reports">
        <form method="GET" class="k-filters">
            <input type="hidden" name="page" value="reports">
            <?php foreach ($boxes as [$name, $label, $options]): ?>
            <label class="u-bx"><span><?= $label ?></span><select name="<?= $name ?>" data-send>
                <?php foreach ($options as $value => $text): ?><option value="<?= h($value) ?>"<?= (string)$filters[$name] === (string)$value ? ' selected' : '' ?>><?= h($text) ?></option><?php endforeach; ?>
            </select></label>
            <?php endforeach; ?>
        </form>
        <?php if ($chosen): ?><p class="k-now"><?= h(reportFilterText($pdo, $filters)) ?> <a href="?page=reports">Clear</a></p><?php endif; ?>
        <table>
            <thead><tr><th>Report</th><th>Records</th><th>Download</th></tr></thead>
            <tbody>
            <?php foreach (reportList() as $type => [$title, $inside, $icon]): $n = reportCount($pdo, $type, $filters); ?>
                <tr>
                    <td><span class="u-who"><span class="u-ava is-box" aria-hidden="true"><i class="fa-solid <?= $icon ?>"></i></span><span><b><?= h($title) ?></b><small><?= h($type === 'partners' ? $inside . ', all years' : $inside) ?></small></span></span></td>
                    <td><b><?= number_format($n) ?></b></td>
                    <td><span class="u-acts">
                    <?php if ($n === 0): ?><small>Nothing to download</small>
                    <?php elseif ($type === 'pictures'): ?><a class="u-btn is-small is-line" href="<?= h($link($type, 'zip')) ?>" aria-label="Download <?= h($title) ?> as a ZIP file"><i class="fa-solid fa-download" aria-hidden="true"></i> ZIP</a>
                    <?php else: ?><a class="u-btn is-small is-line" href="<?= h($link($type, 'pdf')) ?>" target="_blank" rel="noopener" aria-label="<?= h($title) ?> as PDF"><i class="fa-solid fa-file-pdf" aria-hidden="true"></i> PDF</a>
                        <a class="u-btn is-small is-line" href="<?= h($link($type, 'excel')) ?>" aria-label="Download <?= h($title) ?> as Excel"><i class="fa-solid fa-file-excel" aria-hidden="true"></i> Excel</a><?php endif; ?>
                    </span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
