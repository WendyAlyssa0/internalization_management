<?php
/**
 * admin/admin_report_graphs.php: the graphs of the Reports page (admin_reports.php).
 * No library and no internet needed: columns are HTML, rings are SVG. Look: part 11 of asset/css/admin/admin_classic.css.
 *
 *   graphColumns(title, [name => [n, n]], [series names])   one or two colors on top of each other
 *   graphRing(title, [name => n], [name => color number])   parts of a total
 *   reportGraphs(...)                                       which graphs each report has
 */
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/admin_report_data.php';

function graphCard(string $title, string $body, bool $wide = false): string
{
    return '<figure class="g-card' . ($wide ? ' is-wide' : '') . '"><figcaption>' . h($title) . '</figcaption>' . $body . '</figure>';
}

/* $rows: ['Thailand' => [2, 0], ...]. $links: ['Thailand' => 'page to open'] */
function graphColumns(string $title, array $rows, array $series, bool $wide = false, array $links = []): string
{
    if (!$rows) return '';
    $limit = $wide ? 12 : 6;
    if (count($rows) > $limit) {   // the small ones together
        $rest = array_slice($rows, $limit - 1, null, true);
        $rows = array_slice($rows, 0, $limit - 1, true);
        $sum = array_fill(0, count($series), 0);
        foreach ($rest as $v) foreach ($v as $k => $x) $sum[$k] += $x;
        $rows['Others (' . count($rest) . ')'] = $sum;
    }
    $most = max(1, ...array_map('array_sum', array_values($rows)));
    $html = '';
    if (count($series) > 1) {
        $html .= '<p class="g-key">';
        foreach ($series as $k => $name) $html .= '<span><i class="g-' . ($k + 1) . '"></i>' . h($name) . '</span>';
        $html .= '</p>';
    }
    $html .= '<div class="g-cols' . (count($rows) > 5 ? ' is-many' : '') . '">';
    foreach ($rows as $name => $values) {
        $all  = array_sum($values);
        $tip  = count($series) > 1 ? implode(', ', array_map(static fn($s, $v) => $s . ': ' . number_format($v), $series, $values)) : $series[0] . ': ' . number_format($all);
        $bars = '';
        foreach ($values as $k => $v) if ($v > 0) $bars .= '<i class="g-' . ($k + 1) . '" style="flex-grow:' . (int)$v . '"></i>';
        $short = preg_replace(['/ Campus$/', '/^.+\(([A-Z]{2,6})\)$/'], ['', '$1'], (string)$name);
        $tag   = isset($links[$name]) ? 'a href="' . h($links[$name]) . '"' : 'div tabindex="0"';
        $html .= '<' . $tag . ' class="g-col" data-tip="' . h($tip) . '" aria-label="' . h($name . ': ' . $tip) . '">'
               . '<span class="g-bar" style="--n:' . round($all / $most * 100, 1) . '%"><b>' . number_format($all) . '</b><span>' . $bars . '</span></span>'
               . '<small>' . h($short) . '</small></' . strtok($tag, ' ') . '>';
    }
    return graphCard($title, $html . '</div>', $wide);
}

/* $color keeps the same color for the same name, also after a filter */
function graphRing(string $title, array $counts, string $of, array $color, array $links = []): string
{
    $counts = array_filter($counts);
    $all = array_sum($counts);
    if (!$all) return '';
    $arcs = $key = '';
    $from = 0.0;
    $gap = count($counts) > 1 ? 1.2 : 0;
    foreach ($counts as $name => $v) {
        $size = $v / $all * 100;
        $c = $color[$name] ?? 4;
        $arcs .= '<circle class="g-' . $c . '" cx="21" cy="21" r="16" pathLength="100" stroke-dasharray="' . round(max(.6, $size - $gap), 2) . ' 100" stroke-dashoffset="' . round(-$from, 2) . '"/>';
        $text = '<i class="g-' . $c . '"></i><span>' . h($name) . '</span><b>' . number_format($v) . '</b><small>' . round($size) . '%</small>';
        $key .= '<li>' . (isset($links[$name]) ? '<a href="' . h($links[$name]) . '">' . $text . '</a>' : '<div>' . $text . '</div>') . '</li>';
        $from += $size;
    }
    return graphCard($title, '<div class="g-ring"><div><svg viewBox="0 0 42 42" aria-hidden="true">' . $arcs . '</svg><p><b>' . number_format($all) . '</b><small>' . h($of) . '</small></p></div><ul>' . $key . '</ul></div>');
}

/* The graphs of one report */
function reportGraphs(PDO $pdo, string $type, array $f, array $tables): array
{
    $to = static fn(array $change): string => '?' . http_build_query(['page' => 'reports', 'type' => $type] + array_filter(array_merge($f, $change)));
    $groups = ['Student' => 1, 'Faculty' => 2, 'Non-teaching' => 3];
    $groupLinks = $f['group'] === '' ? array_combine(array_keys($groups), array_map(static fn($g) => $to(['group' => $g]), array_keys($groups))) : [];
    $two = static function (array $rows, string $key): array {   // [name => [outbound, inbound]], the biggest first
        $out = [];
        foreach ($rows as $r) { $out[$r[$key]] ??= [0, 0]; $out[$r[$key]][$r['dir'] === 'Inbound' ? 1 : 0]++; }
        uasort($out, static fn($a, $b) => array_sum($b) <=> array_sum($a));
        return $out;
    };
    $one = static fn(array $counts): array => array_map(static fn($v) => [$v], $counts);
    $ways = ['Outbound', 'Inbound'];
    $people = in_array($type, ['mobility', 'participants', 'evaluation'], true) ? reportPeople($pdo, $f) : [];

    $out = match ($type) {
        'mobility' => (static function () use ($people, $two, $ways, $groups, $groupLinks) {
            $moving = reportMoving($people);
            return [graphColumns('People by country', $two($moving, 'country'), $ways), graphRing('People by group', reportCountBy($moving, 'group'), 'people', $groups, $groupLinks)];
        })(),
        'participants' => [
            graphColumns('Participants by status', $two($people, 'label'), $ways),
            graphRing('Participants by group', reportCountBy($people, 'group'), 'records', $groups, $groupLinks),
        ],
        'programs' => (static function () use ($pdo, $f, $one) {
            $programs = reportPrograms($pdo, $f);
            $asked = [];
            foreach ($programs as $p) if ($p['applicants'] > 0) $asked[$p['name']] = [$p['approved'], $p['applicants'] - $p['approved']];
            uasort($asked, static fn($a, $b) => array_sum($b) <=> array_sum($a));
            $country = graphColumns('Programs by country', $one(reportCountBy($programs, 'country')), ['Programs']);
            return [$asked ? graphColumns('Applicants of each program', $asked, ['Approved', 'Not yet']) : graphRing('Programs by direction', reportCountBy($programs, 'dir'), 'programs', ['Outbound' => 1, 'Inbound' => 2]), $country];
        })(),
        'partners' => (static function () use ($pdo, $one) {
            $partners = reportPartners($pdo);
            return [graphColumns('Partners by country', $one(reportCountBy($partners, 'country')), ['Partners']),
                    graphRing('Agreements', reportCountBy($partners, 'agreement'), 'partners', ['Valid' => 1, 'Ends soon' => 2, 'No end date' => 3, 'Ended' => 4])];
        })(),
        'campus' => (static function () use ($pdo, $tables, $to, $f) {
            $rows = $links = [];
            $ids = array_flip(reportCampuses($pdo));
            foreach ($tables[0][2] as [$name, $all, , $approved, $traveling, $completed]) {
                $rows[$name] = [$approved + $traveling + $completed, $all - $approved - $traveling - $completed];
                if (!$f['campus'] && isset($ids[$name])) $links[$name] = $to(['campus' => $ids[$name]]);
            }
            return [graphColumns('Applications of each campus', $rows, ['Approved', 'Not yet'], true, $links)];
        })(),
        'evaluation' => (static function () use ($people, $two, $ways, $one) {
            $years = $two($people, 'year'); ksort($years);
            $status = reportCountBy($people, 'label');
            return [graphColumns('People by school year', $years, $ways), graphColumns('People by status', $one($status), ['People'])];
        })(),
        'narrative' => (static function () use ($pdo, $f, $one) {
            $weekly = reportWeekly($pdo, $f);
            $weeks = [];
            foreach ($weekly as $w) $weeks[$w['week']] = ($weeks[$w['week']] ?? 0) + 1;
            ksort($weeks);
            return [graphColumns('Reports each week', $one(array_combine(array_map(static fn($w) => 'Week ' . $w, array_keys($weeks)), $weeks)), ['Reports']),
                    graphRing('Progress', reportCountBy($weekly, 'status'), 'reports', ['Completed' => 1, 'Ongoing' => 3, 'Delayed' => 2])];
        })(),
        'pictures' => [graphColumns('Where the photos come from', array_column(array_map(static fn($r) => [$r[0], [$r[1]]], $tables[0][2] ?? []), 1, 0), ['Photos'], true)],
        default => [],
    };
    return array_values(array_filter($out));
}
