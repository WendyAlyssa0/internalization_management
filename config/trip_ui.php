<?php
/**
 * Parts shared by Mobility & Travel, Post-program, Forms & Templates and Application Details
 * (applicant portal): the blue banner with the globe, the application tabs, a small card, the
 * PSU -> country ticket and a list of facts.
 * Look: asset/css/user/user_trip.css. Globe: asset/js/public/globe.js.
 */
if (!function_exists('tripBanner')) {

    function tripE($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

    /**
     * The blue banner. All keys are optional:
     *   tag     yellow label on top            title  [before, yellow words, after]
     *   text    one short line                 to     country name: draws a line on the globe
     *   button  [link, label]                  ring   [approved, total]
     *   small   true = lower banner, for list pages (admin)
     *   steps   [[label, icon, state], ...]    state = done | now | fail | ''
     */
    function tripBanner(array $o): string
    {
        [$a, $b, $c] = array_pad((array)($o['title'] ?? []), 3, '');
        $to   = trim((string)($o['to'] ?? ''));
        $html = '<header class="u-ban' . (!empty($o['ring']) ? ' has-ring' : '') . (!empty($o['small']) ? ' is-small' : '') . '">'
              . '<canvas id="globeBg" data-place="trip"' . ($to !== '' ? ' data-to="' . tripE($to) . '"' : '') . ' aria-hidden="true"></canvas>'
              . '<div class="u-ban-in">';
        if (!empty($o['tag'])) $html .= '<span class="u-tag is-gold">' . tripE($o['tag']) . '</span>';
        $html .= '<h2>' . tripE($a) . ($b !== '' ? ($a !== '' ? ' ' : '') . '<em>' . tripE($b) . '</em>' : '') . tripE($c) . '</h2>';
        if (!empty($o['text'])) $html .= '<p>' . tripE($o['text']) . '</p>';
        if (!empty($o['button'])) $html .= '<a class="u-btn is-white" href="' . tripE($o['button'][0]) . '">' . tripE($o['button'][1]) . '</a>';
        if (!empty($o['steps'])) {
            $html .= '<ol class="u-steps" aria-label="Progress" id="mobility-progress">';
            foreach ($o['steps'] as $i => [$label, $icon, $state]) {
                $mark = $state === 'done' ? '<i class="fa-solid fa-check"></i>'
                      : ($state === 'now' || $state === 'fail' ? '<i class="fa-solid ' . tripE($icon) . '"></i>' : ($i + 1));
                $html .= '<li' . ($state !== '' ? ' class="is-' . tripE($state) . '"' : '') . ($state === 'now' ? ' aria-current="step"' : '') . '>'
                       . '<b aria-hidden="true">' . $mark . '</b><span>' . tripE($label) . '</span></li>';
            }
            $html .= '</ol>';
        }
        $html .= '</div>';
        if (!empty($o['ring'])) {
            [$done, $all] = $o['ring'];
            $html .= '<div class="u-ring" style="--p:' . (int)round($done / max(1, $all) * 100) . '%"><b>' . (int)$done . ' / ' . (int)$all . '</b>approved</div>';
        }
        return $html . '</header>';
    }

    /** Tabs to choose an application. $apps = [[link, name, status, is it open now], ...]. Nothing when there is only one. */
    function tripApps(array $apps): string
    {
        if (count($apps) < 2) return '';
        $html = '<nav class="u-apps" aria-label="Choose application">';
        foreach ($apps as [$href, $name, $status, $on]) {
            $html .= '<a href="' . tripE($href) . '"' . ($on ? ' class="is-on" aria-current="true"' : '') . '><strong>' . tripE($name) . '</strong><small>' . tripE($status) . '</small></a>';
        }
        return $html . '</nav>';
    }

    /** Label and value rows. $rows = [label => value]; empty values are left out. */
    function tripRows(array $rows): string
    {
        $html = '';
        foreach ($rows as $label => $value) {
            if (trim((string)$value) !== '') $html .= '<div><dt>' . tripE($label) . '</dt><dd>' . tripE($value) . '</dd></div>';
        }
        return '<dl class="u-rows">' . $html . '</dl>';
    }

    /** Blue top of the ticket: PSU -> country. $left and $right are the two small texts above it. */
    function tripTicketTop(string $left, string $right, string $to, string $rightId = ''): string
    {
        return '<div class="u-pass-top"><small><span>' . tripE($left) . '</span><span' . ($rightId !== '' ? ' id="' . tripE($rightId) . '"' : '') . '>' . tripE($right) . '</span></small>'
             . '<p class="u-route"><strong>PSU</strong><s aria-hidden="true"></s><i class="fa-solid fa-plane" aria-hidden="true"></i><span class="u-sr">to</span><s aria-hidden="true"></s><strong>' . tripE($to) . '</strong></p></div>';
    }

    /** Loads the shared look. Put it once at the top of a page. */
    function tripAssets(string $base = '../asset/'): string
    {
        $file = 'css/user/user_trip.css';
        return '<link rel="stylesheet" href="' . $base . $file . '?v=' . (int)@filemtime(__DIR__ . '/../asset/' . $file) . '">';
    }

    /** Loads the globe (and, with $files, the script of the upload boxes). Put it once at the end of a page. */
    function tripScripts(bool $files = false, string $base = '../asset/'): string
    {
        $html = '';
        foreach (array_filter(['js/public/globe.js', $files ? 'js/user/user_upload_box.js' : '']) as $file) {
            $html .= '<script src="' . $base . $file . '?v=' . (int)@filemtime(__DIR__ . '/../asset/' . $file) . '"></script>' . "\n";
        }
        return $html;
    }
}
