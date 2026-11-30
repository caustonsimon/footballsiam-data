<?php
/**
 * FS Charts v1 (30 Nov 2026)
 *
 * One chart library for match, club and player pages (and Siam Scout).
 * Simon, 30 Nov 2026: "needs to be very chart heavy with same charts for each
 * club and player we can build siam scout off these directly going forward."
 *
 * Every chart is a pure function: data in, inline SVG or HTML out. Nothing is
 * fetched or written here. House look: green #0A3B25 for the home / primary
 * series, dark gold #b98f1c for the away / secondary series (gold #e3c567 for
 * fills and rules, never for text on white), Lato labels.
 * No source labels anywhere (Simon, 30 Nov 2026).
 *
 * Pitch coordinates: 105 x 68, x towards the goal being attacked.
 *
 *   fs_ch_shotmap_match($shots)        both teams on one pitch, home attacking left
 *   fs_ch_shotmap_half($shots, $col)   one team or player, half pitch attacking up
 *   fs_ch_goalmouth($shots)            where shots on target crossed the line
 *   fs_ch_xg_race($shots, $end)        cumulative xG by minute, goals marked
 *   fs_ch_momentum($pts)               minute-by-minute pressure bars
 *   fs_ch_avgpos($players, $col)       average positions, sized by passes
 *   fs_ch_touchmap($pts, $col)         touch density (player and club pages)
 *   fs_ch_zones($h, $a)                attacking side split
 *   fs_ch_pctl($rows)                  percentile bars (player and club pages)
 *   fs_ch_line($series, $opt)          small line chart (form, ratings, xG trend)
 *   fs_ch_css()                        the shared styles, printed once a page
 */

if (!defined('ABSPATH')) return;
if (!defined('FS_CH_VER')) define('FS_CH_VER', '1.0.0');

function fs_ch_cols() { return ['h' => '#0A3B25', 'a' => '#b98f1c', 'gold' => '#e3c567', 'line' => '#c9d3ce', 'turf' => '#f4f7f5', 'mut' => '#767676']; }

function fs_ch_n($v, $d = 1) { return number_format((float) $v, $d, '.', ''); }

/** Pitch lines for a horizontal 105 x 68 pitch. */
function fs_ch_pitch_h() {
    $c = fs_ch_cols()['line'];
    return '<g fill="none" stroke="' . $c . '" stroke-width=".35">'
        . '<rect x="0" y="0" width="105" height="68"/><line x1="52.5" y1="0" x2="52.5" y2="68"/><circle cx="52.5" cy="34" r="9.15"/>'
        . '<rect x="0" y="13.84" width="16.5" height="40.32"/><rect x="88.5" y="13.84" width="16.5" height="40.32"/>'
        . '<rect x="0" y="24.84" width="5.5" height="18.32"/><rect x="99.5" y="24.84" width="5.5" height="18.32"/>'
        . '<path d="M16.5 26.69a9.15 9.15 0 0 1 0 14.62M88.5 26.69a9.15 9.15 0 0 0 0 14.62"/>'
        . '<rect x="-1.6" y="30.34" width="1.6" height="7.32"/><rect x="105" y="30.34" width="1.6" height="7.32"/></g>'
        . '<g fill="' . $c . '"><circle cx="11" cy="34" r=".45"/><circle cx="94" cy="34" r=".45"/><circle cx="52.5" cy="34" r=".45"/></g>';
}

/** Pitch lines for a vertical pitch, 68 wide, attacking up. $half: only the attacking half. */
function fs_ch_pitch_v($half = false) {
    $c = fs_ch_cols()['line'];
    $g = '<g fill="none" stroke="' . $c . '" stroke-width=".35">';
    if ($half) {
        $g .= '<rect x="0" y="0" width="68" height="52.5"/><path d="M24.85 52.5a9.15 9.15 0 0 1 18.3 0"/>';
    } else {
        $g .= '<rect x="0" y="0" width="68" height="105"/><line x1="0" y1="52.5" x2="68" y2="52.5"/><circle cx="34" cy="52.5" r="9.15"/>'
            . '<rect x="13.84" y="88.5" width="40.32" height="16.5"/><rect x="24.84" y="99.5" width="18.32" height="5.5"/>'
            . '<path d="M26.69 88.5a9.15 9.15 0 0 1 14.62 0"/>';
    }
    $g .= '<rect x="13.84" y="0" width="40.32" height="16.5"/><rect x="24.84" y="0" width="18.32" height="5.5"/>'
        . '<path d="M26.69 16.5a9.15 9.15 0 0 0 14.62 0"/><rect x="30.34" y="-1.6" width="7.32" height="1.6"/></g>';
    return $g;
}

function fs_ch_r($xg) { return 0.9 + sqrt(max(0, (float) $xg)) * 3.1; }

/** One shot marker. Goals solid with a dark ring, on target shaded, the rest faint. */
function fs_ch_shot_dot($cx, $cy, $s, $col) {
    $r = fs_ch_r($s['xg']);
    $t = esc_attr(trim(($s['player'] ?? '') . ' ' . ($s['min'] ?? '') . "' · xG " . fs_ch_n($s['xg'], 2) . ' · ' . ($s['label'] ?? '')));
    if (!empty($s['goal'])) {
        return '<circle class="sd g" cx="' . fs_ch_n($cx, 2) . '" cy="' . fs_ch_n($cy, 2) . '" r="' . fs_ch_n($r, 2) . '" fill="' . $col . '" stroke="#111" stroke-width=".7"><title>' . $t . '</title></circle>';
    }
    $op = !empty($s['on']) ? '.35' : '.08';
    return '<circle class="sd" cx="' . fs_ch_n($cx, 2) . '" cy="' . fs_ch_n($cy, 2) . '" r="' . fs_ch_n($r, 2) . '" fill="' . $col . '" fill-opacity="' . $op . '" stroke="' . $col . '" stroke-width=".4"><title>' . $t . '</title></circle>';
}

/** Match shot map: home shots on the left half (mirrored), away on the right. */
function fs_ch_shotmap_match($shots) {
    $C = fs_ch_cols();
    $o = '<svg class="fsch-pitch" viewBox="-3 -3 111 74" role="img" aria-label="Shot map"><rect x="-3" y="-3" width="111" height="74" fill="' . $C['turf'] . '"/>' . fs_ch_pitch_h();
    usort($shots, function ($a, $b) { return ($a['goal'] ?? 0) <=> ($b['goal'] ?? 0) ?: $b['xg'] <=> $a['xg']; });
    foreach ($shots as $s) {
        if ($s['side'] === 0) $o .= fs_ch_shot_dot(105 - $s['x'], 68 - $s['y'], $s, $C['h']);
        else $o .= fs_ch_shot_dot($s['x'], $s['y'], $s, $C['a']);
    }
    return $o . '</svg>';
}

/** Half-pitch shot map for one team or player, attacking up. */
function fs_ch_shotmap_half($shots, $col = '#0A3B25') {
    $o = '<svg class="fsch-pitch half" viewBox="-3 -3 74 58" role="img" aria-label="Shot map"><rect x="-3" y="-3" width="74" height="58" fill="' . fs_ch_cols()['turf'] . '"/>' . fs_ch_pitch_v(true);
    usort($shots, function ($a, $b) { return ($a['goal'] ?? 0) <=> ($b['goal'] ?? 0) ?: $b['xg'] <=> $a['xg']; });
    foreach ($shots as $s) {
        if ($s['x'] < 52.5) continue;
        $o .= fs_ch_shot_dot($s['y'], 105 - $s['x'], $s, $col);
    }
    return $o . '</svg>';
}

/** Goal-mouth view. Shot "gx" 0..2 across the goal, "gy" 0..~0.67 up from the line. */
function fs_ch_goalmouth($shots) {
    $C = fs_ch_cols();
    $W = 2; $H = 0.6667;
    $o = '<svg class="fsch-goal" viewBox="-0.35 -0.2 2.7 1.0" role="img" aria-label="Shots on target"><rect x="-0.35" y="-0.2" width="2.7" height="1" fill="#fff"/>'
        . '<line x1="-0.35" y1="' . $H . '" x2="2.35" y2="' . $H . '" stroke="' . $C['line'] . '" stroke-width=".012"/>'
        . '<path d="M0 ' . $H . 'V0H' . $W . 'V' . $H . '" fill="none" stroke="#111" stroke-width=".035"/>';
    for ($i = 1; $i < 8; $i++) $o .= '<line x1="' . fs_ch_n($i * $W / 8, 3) . '" y1="0" x2="' . fs_ch_n($i * $W / 8, 3) . '" y2="' . $H . '" stroke="#e6e6e6" stroke-width=".006"/>';
    for ($i = 1; $i < 3; $i++) $o .= '<line x1="0" y1="' . fs_ch_n($i * $H / 3, 3) . '" x2="' . $W . '" y2="' . fs_ch_n($i * $H / 3, 3) . '" stroke="#e6e6e6" stroke-width=".006"/>';
    foreach ($shots as $s) {
        if (!isset($s['gx']) || $s['gx'] === null) continue;
        if (empty($s['on']) && empty($s['goal'])) continue;
        $col = $s['side'] === 1 ? $C['a'] : $C['h'];
        $x = max(0.02, min($W - 0.02, (float) $s['gx'])); $y = max(0.02, min($H - 0.02, $H - (float) $s['gy']));
        $r = 0.025 + sqrt(max(0, (float) ($s['xgot'] ?? $s['xg']))) * 0.06;
        $t = esc_attr(trim(($s['player'] ?? '') . ' ' . ($s['min'] ?? '') . "' · xGOT " . fs_ch_n($s['xgot'] ?? 0, 2)));
        $o .= !empty($s['goal'])
            ? '<circle cx="' . fs_ch_n($x, 3) . '" cy="' . fs_ch_n($y, 3) . '" r="' . fs_ch_n($r, 3) . '" fill="' . $col . '" stroke="#111" stroke-width=".014"><title>' . $t . '</title></circle>'
            : '<circle cx="' . fs_ch_n($x, 3) . '" cy="' . fs_ch_n($y, 3) . '" r="' . fs_ch_n($r, 3) . '" fill="' . $col . '" fill-opacity=".35" stroke="' . $col . '" stroke-width=".008"><title>' . $t . '</title></circle>';
    }
    return $o . '</svg>';
}

/** Cumulative xG by minute for two sides, goals marked. $shots: side, min, xg, goal, player. */
function fs_ch_xg_race($shots, $end = 90) {
    $C = fs_ch_cols();
    $W = 640; $H = 230; $L = 34; $R = 14; $T = 14; $B = 26;
    $end = max(90, (int) $end);
    foreach ($shots as $s) $end = max($end, (int) $s['min']);
    usort($shots, function ($a, $b) { return $a['min'] <=> $b['min']; });
    $cum = [0, 0]; $pts = [[[0, 0]], [[0, 0]]]; $goals = [];
    foreach ($shots as $s) {
        $i = $s['side'];
        $pts[$i][] = [$s['min'], $cum[$i]];
        $cum[$i] += (float) $s['xg'];
        $pts[$i][] = [$s['min'], $cum[$i]];
        if (!empty($s['goal'])) $goals[] = [$i, $s['min'], $cum[$i], $s['player'] ?? ''];
    }
    $max = max(1, ceil(max($cum[0], $cum[1]) * 2) / 2);
    $X = function ($m) use ($L, $W, $R, $end) { return $L + ($W - $L - $R) * $m / $end; };
    $Y = function ($v) use ($T, $H, $B, $max) { return $H - $B - ($H - $T - $B) * $v / $max; };
    $o = '<svg class="fsch-line" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Expected goals race">';
    for ($v = 0; $v <= $max + 1e-9; $v += ($max > 3 ? 1 : 0.5)) {
        $y = $Y($v);
        $o .= '<line x1="' . $L . '" y1="' . fs_ch_n($y) . '" x2="' . ($W - $R) . '" y2="' . fs_ch_n($y) . '" stroke="#eee"/><text x="' . ($L - 6) . '" y="' . fs_ch_n($y + 4) . '" text-anchor="end" class="ax">' . fs_ch_n($v, 1) . '</text>';
    }
    foreach ([0, 15, 30, 45, 60, 75, 90] as $m) $o .= '<text x="' . fs_ch_n($X($m)) . '" y="' . ($H - 8) . '" text-anchor="middle" class="ax">' . $m . "'</text>";
    $o .= '<line x1="' . fs_ch_n($X(45)) . '" y1="' . $T . '" x2="' . fs_ch_n($X(45)) . '" y2="' . ($H - $B) . '" stroke="#ddd" stroke-dasharray="3 3"/>';
    foreach ([0, 1] as $i) {
        $pts[$i][] = [$end, $cum[$i]];
        $d = '';
        foreach ($pts[$i] as $k => $p) $d .= ($k ? 'L' : 'M') . fs_ch_n($X($p[0])) . ' ' . fs_ch_n($Y($p[1]));
        $o .= '<path d="' . $d . '" fill="none" stroke="' . ($i ? $C['a'] : $C['h']) . '" stroke-width="2.6" stroke-linejoin="round"/>';
    }
    foreach ($goals as $g) {
        $col = $g[0] ? $C['a'] : $C['h'];
        $x = $X($g[1]); $y = $Y($g[2]);
        $o .= '<circle cx="' . fs_ch_n($x) . '" cy="' . fs_ch_n($y) . '" r="6" fill="#e3c567" stroke="' . $col . '" stroke-width="2.5"/>';
        $lab = preg_replace('/^.*\s/u', '', (string) $g[3]);
        $o .= '<text x="' . fs_ch_n($x) . '" y="' . fs_ch_n($y - 11) . '" text-anchor="middle" class="gl" fill="' . $col . '">' . esc_html($lab . ' ' . $g[1] . "'") . '</text>';
    }
    return $o . '</svg>';
}

/** Momentum: one bar a minute, home up (green), away down (gold). $pts: [[min, value -100..100]]. */
function fs_ch_momentum($pts, $goals = []) {
    $C = fs_ch_cols();
    if (!$pts) return '';
    $W = 640; $H = 120; $mid = 60;
    $end = 90; foreach ($pts as $p) $end = max($end, (int) $p[0]);
    $bw = ($W - 20) / ($end + 1);
    $o = '<svg class="fsch-line" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Momentum"><line x1="10" y1="' . $mid . '" x2="' . ($W - 10) . '" y2="' . $mid . '" stroke="#ddd"/>';
    foreach ($pts as $p) {
        $v = max(-100, min(100, (float) $p[1]));
        $h = abs($v) / 100 * ($mid - 6);
        $x = 10 + $p[0] * $bw;
        $o .= '<rect x="' . fs_ch_n($x) . '" y="' . fs_ch_n($v >= 0 ? $mid - $h : $mid) . '" width="' . fs_ch_n(max(1, $bw - 1.2)) . '" height="' . fs_ch_n($h) . '" fill="' . ($v >= 0 ? $C['h'] : $C['gold']) . '"/>';
    }
    foreach ($goals as $g) {
        $x = 10 + $g[1] * $bw + $bw / 2;
        $y = $g[0] ? $H - 6 : 6;
        $o .= '<circle cx="' . fs_ch_n($x) . '" cy="' . $y . '" r="4.5" fill="#fff" stroke="' . ($g[0] ? $C['a'] : $C['h']) . '" stroke-width="2"/>';
    }
    $x45 = 10 + 45.5 * $bw;
    $o .= '<line x1="' . fs_ch_n($x45) . '" y1="4" x2="' . fs_ch_n($x45) . '" y2="' . ($H - 4) . '" stroke="#ddd" stroke-dasharray="3 3"/><text x="' . fs_ch_n($x45 + 4) . '" y="12" class="ax ht">HT</text>';
    return $o . '</svg>';
}

/** Average positions for one team on a vertical pitch, attacking up. $players: name, x, y (team frame), n (passes), starter. */
function fs_ch_avgpos($players, $col = '#0A3B25') {
    $o = '<svg class="fsch-pitch v" viewBox="-3 -3 74 111" role="img" aria-label="Average positions"><rect x="-3" y="-3" width="74" height="111" fill="' . fs_ch_cols()['turf'] . '"/>' . fs_ch_pitch_v(false);
    $max = 1; foreach ($players as $p) $max = max($max, (int) $p['n']);
    foreach ($players as $p) {
        if (empty($p['starter'])) continue;
        $cx = 68 - (float) $p['y']; $cy = 105 - (float) $p['x'];
        $r = 2.2 + 2.6 * sqrt(max(0, (int) $p['n']) / $max);
        $nm = preg_replace('/^.*\s/u', '', (string) $p['name']);
        $o .= '<circle cx="' . fs_ch_n($cx, 2) . '" cy="' . fs_ch_n($cy, 2) . '" r="' . fs_ch_n($r, 2) . '" fill="' . $col . '" stroke="#e3c567" stroke-width=".5"><title>' . esc_attr($p['name'] . ' · ' . (int) $p['n'] . ' passes') . '</title></circle>'
            . '<text x="' . fs_ch_n($cx, 2) . '" y="' . fs_ch_n($cy + $r + 3.2, 2) . '" text-anchor="middle" class="pl">' . esc_html(mb_substr($nm, 0, 12)) . '</text>';
    }
    return $o . '</svg>';
}

/** Touch density on a horizontal pitch: a 21 x 14 grid of cells shaded by share of touches. $pts: [[x, y]]. */
function fs_ch_touchmap($pts, $col = '#0A3B25') {
    $gx = 21; $gy = 14; $cw = 105 / $gx; $chh = 68 / $gy;
    $grid = array_fill(0, $gx * $gy, 0);
    foreach ($pts as $p) {
        $i = min($gx - 1, max(0, (int) floor($p[0] / $cw)));
        $j = min($gy - 1, max(0, (int) floor($p[1] / $chh)));
        $grid[$j * $gx + $i]++;
    }
    // light smoothing so a season map reads as zones, not dots
    $sm = $grid;
    for ($j = 0; $j < $gy; $j++) for ($i = 0; $i < $gx; $i++) {
        $s = 0; $w = 0;
        for ($dj = -1; $dj <= 1; $dj++) for ($di = -1; $di <= 1; $di++) {
            $ii = $i + $di; $jj = $j + $dj;
            if ($ii < 0 || $jj < 0 || $ii >= $gx || $jj >= $gy) continue;
            $k = ($di === 0 && $dj === 0) ? 2 : 1;
            $s += $grid[$jj * $gx + $ii] * $k; $w += $k;
        }
        $sm[$j * $gx + $i] = $s / $w;
    }
    $max = max(0.0001, max($sm));
    $o = '<svg class="fsch-pitch" viewBox="-3 -3 111 74" role="img" aria-label="Touch map"><rect x="-3" y="-3" width="111" height="74" fill="' . fs_ch_cols()['turf'] . '"/>';
    for ($j = 0; $j < $gy; $j++) for ($i = 0; $i < $gx; $i++) {
        $v = $sm[$j * $gx + $i] / $max;
        if ($v < 0.04) continue;
        $o .= '<rect x="' . fs_ch_n($i * $cw, 2) . '" y="' . fs_ch_n($j * $chh, 2) . '" width="' . fs_ch_n($cw + .05, 2) . '" height="' . fs_ch_n($chh + .05, 2) . '" fill="' . $col . '" fill-opacity="' . fs_ch_n(0.06 + 0.84 * $v, 2) . '"/>';
    }
    return $o . fs_ch_pitch_h() . '<path d="M44 -1.8h17" stroke="#e3c567" stroke-width=".7" marker-end="url(#fschA)"/><defs><marker id="fschA" viewBox="0 0 6 6" refX="5" refY="3" markerWidth="3" markerHeight="3" orient="auto"><path d="M0 0L6 3L0 6z" fill="#e3c567"/></marker></defs></svg>';
}

/** Attacking side split: left / centre / right shares for each side (percent), one split bar a team. */
function fs_ch_zones($h, $a, $names = ['', '']) {
    $C = fs_ch_cols();
    $row = function ($z, $cols, $nm) {
        if (!$z) return '';
        $o = '<div class="fsch-zrow"><div class="zn">' . esc_html($nm) . '</div><div class="zs">';
        foreach (['left' => 'Left', 'center' => 'Centre', 'right' => 'Right'] as $i => $lab) {
            $v = (int) ($z[$i] ?? 0);
            $o .= '<span style="flex:' . max(1, $v) . ';background:' . $cols[$i] . '"><b>' . $v . '%</b><small>' . $lab . '</small></span>';
        }
        return $o . '</div></div>';
    };
    return '<div class="fsch-zones">'
        . $row($h, ['left' => '#0A3B25', 'center' => '#2f6b4c', 'right' => '#0A3B25'], $names[0])
        . $row($a, ['left' => '#b98f1c', 'center' => '#d4ae45', 'right' => '#b98f1c'], $names[1])
        . '<p class="zk">Share of attacks down each side of the pitch, as each team saw it.</p></div>';
}

/** Percentile bars. $rows: [label, value text, percentile 0-100, group]. Same order on every page. */
function fs_ch_pctl($rows, $note = '') {
    $o = '<div class="fsch-pctl">';
    $grp = null;
    foreach ($rows as $r) {
        if (isset($r[3]) && $r[3] !== $grp) { $grp = $r[3]; $o .= '<div class="pg">' . esc_html($grp) . '</div>'; }
        $p = $r[2] === null ? null : max(0, min(100, (int) $r[2]));
        $cls = $p === null ? 'na' : ($p >= 80 ? 'top' : ($p >= 60 ? 'good' : ($p >= 40 ? 'mid' : 'low')));
        $o .= '<div class="pr ' . $cls . '"><span class="pl">' . esc_html($r[0]) . '</span><span class="pt"><i style="width:' . ($p === null ? 0 : max(2, $p)) . '%"></i></span><span class="pv">' . esc_html($r[1]) . '</span><span class="pp">' . ($p === null ? '–' : $p) . '</span></div>';
    }
    if ($note) $o .= '<p class="pn">' . esc_html($note) . '</p>';
    return $o . '</div>';
}

/** Small line chart. $series: [[label, color, [[x label, value], ...]], ...]. $opt: min, max, ref (reference line), fmt decimals. */
function fs_ch_line($series, $opt = []) {
    $W = 640; $H = 200; $L = 36; $R = 14; $T = 14; $B = 28;
    $n = 0; $vals = [];
    foreach ($series as $s) { $n = max($n, count($s[2])); foreach ($s[2] as $p) if ($p[1] !== null) $vals[] = (float) $p[1]; }
    if (!$n || !$vals) return '';
    $min = $opt['min'] ?? floor(min($vals)); $max = $opt['max'] ?? ceil(max($vals));
    if ($max <= $min) $max = $min + 1;
    $dec = $opt['fmt'] ?? 1;
    $X = function ($i) use ($L, $W, $R, $n) { return $n === 1 ? ($L + $W - $R) / 2 : $L + ($W - $L - $R) * $i / ($n - 1); };
    $Y = function ($v) use ($T, $H, $B, $min, $max) { return $H - $B - ($H - $T - $B) * ($v - $min) / ($max - $min); };
    $o = '<svg class="fsch-line" viewBox="0 0 ' . $W . ' ' . $H . '" role="img">';
    $steps = 4;
    for ($k = 0; $k <= $steps; $k++) {
        $v = $min + ($max - $min) * $k / $steps; $y = $Y($v);
        $o .= '<line x1="' . $L . '" y1="' . fs_ch_n($y) . '" x2="' . ($W - $R) . '" y2="' . fs_ch_n($y) . '" stroke="#eee"/><text x="' . ($L - 6) . '" y="' . fs_ch_n($y + 4) . '" text-anchor="end" class="ax">' . fs_ch_n($v, $dec) . '</text>';
    }
    if (isset($opt['ref'])) { $y = $Y($opt['ref']); $o .= '<line x1="' . $L . '" y1="' . fs_ch_n($y) . '" x2="' . ($W - $R) . '" y2="' . fs_ch_n($y) . '" stroke="#e3c567" stroke-width="1.5" stroke-dasharray="5 4"/>'; }
    $labs = $series[0][2];
    $every = max(1, (int) ceil($n / 10));
    foreach ($labs as $i => $p) if ($i % $every === 0 || $i === $n - 1) $o .= '<text x="' . fs_ch_n($X($i)) . '" y="' . ($H - 9) . '" text-anchor="middle" class="ax">' . esc_html($p[0]) . '</text>';
    foreach ($series as $s) {
        $d = ''; $dots = '';
        foreach ($s[2] as $i => $p) {
            if ($p[1] === null) continue;
            $d .= ($d === '' ? 'M' : 'L') . fs_ch_n($X($i)) . ' ' . fs_ch_n($Y($p[1]));
            $dots .= '<circle cx="' . fs_ch_n($X($i)) . '" cy="' . fs_ch_n($Y($p[1])) . '" r="3.4" fill="#fff" stroke="' . $s[1] . '" stroke-width="2"><title>' . esc_attr($p[0] . ': ' . fs_ch_n($p[1], $dec)) . '</title></circle>';
        }
        $o .= '<path d="' . $d . '" fill="none" stroke="' . $s[1] . '" stroke-width="2.4" stroke-linejoin="round"/>' . $dots;
    }
    return $o . '</svg>';
}

/** Legend chips. $items: [[label, color, hollow?]]. */
function fs_ch_legend($items) {
    $o = '<div class="fsch-leg">';
    foreach ($items as $it) $o .= '<span><i style="' . (!empty($it[2]) ? 'background:transparent;border:2px solid ' . $it[1] : 'background:' . $it[1]) . '"></i>' . esc_html($it[0]) . '</span>';
    return $o . '</div>';
}

function fs_ch_css() {
    return <<<'CSS'
.fsch-pitch,.fsch-line,.fsch-goal{display:block;width:100%;height:auto}
.fsch-pitch.half{max-width:420px;margin:0 auto}
.fsch-pitch.v{max-width:300px;margin:0 auto}
.fsch-line .ax{font:700 11px Lato,sans-serif;fill:#767676}
.fsch-line .ax.ht{font-size:10px;fill:#999}
.fsch-line .gl{font:900 11px Lato,sans-serif}
.fsch-pitch .pl{font:700 2.3px Lato,sans-serif;fill:#111;paint-order:stroke;stroke:#f4f7f5;stroke-width:.6px}
.fsch-pitch .sd{cursor:default}
.fsch-leg{display:flex;flex-wrap:wrap;gap:6px 16px;font:700 12px Lato,sans-serif;color:#555;margin:8px 0 2px}
.fsch-leg span{display:inline-flex;align-items:center;gap:6px}
.fsch-leg i{display:inline-block;width:11px;height:11px;border-radius:50%}
.fsch-card{background:#fff;border:1px solid #eee;border-radius:10px;padding:14px;margin:0 0 14px}
.fsch-card h4{font:900 12px Lato,sans-serif;letter-spacing:1px;text-transform:uppercase;color:#0A3B25;margin:0 0 10px;padding-bottom:6px;border-bottom:2px solid #e3c567}
.fsch-card h4 small{font-weight:700;color:#767676;text-transform:none;letter-spacing:0;margin-left:6px}
.fsch-grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.fsch-zones{display:grid;gap:12px}
.fsch-zrow{display:grid;grid-template-columns:110px 1fr;align-items:center;gap:12px}
.fsch-zrow .zn{font:900 12px Lato,sans-serif;text-transform:uppercase;letter-spacing:.5px;color:#333}
.fsch-zrow .zs{display:flex;gap:3px;height:46px;border-radius:8px;overflow:hidden}
.fsch-zrow .zs span{display:flex;flex-direction:column;align-items:center;justify-content:center;color:#fff;min-width:0}
.fsch-zrow .zs b{font:900 15px Lato,sans-serif;line-height:1}
.fsch-zrow .zs small{font:700 10px Lato,sans-serif;text-transform:uppercase;letter-spacing:.6px;opacity:.85;margin-top:3px}
.fsch-zones .zk{font:12px Lato,sans-serif;color:#767676;margin:2px 0 0}
.fsch-pctl{font-family:Lato,sans-serif}
.fsch-pctl .pg{font-size:11px;font-weight:900;letter-spacing:1px;text-transform:uppercase;color:#0A3B25;margin:14px 0 4px;padding-bottom:4px;border-bottom:2px solid #e3c567}
.fsch-pctl .pg:first-child{margin-top:0}
.fsch-pctl .pr{display:grid;grid-template-columns:minmax(120px,1.3fr) 2fr 56px 34px;align-items:center;gap:10px;padding:6px 0;border-bottom:1px solid #f0f0f0;font-size:13px}
.fsch-pctl .pl{color:#333;font-weight:700}
.fsch-pctl .pt{height:10px;background:#eef1ef;border-radius:5px;overflow:hidden}
.fsch-pctl .pt i{display:block;height:100%;border-radius:5px}
.fsch-pctl .top .pt i{background:#0A3B25}.fsch-pctl .good .pt i{background:#3d7a5a}.fsch-pctl .mid .pt i{background:#e3c567}.fsch-pctl .low .pt i{background:#d9a441}
.fsch-pctl .pv{text-align:right;color:#555;font-weight:700}
.fsch-pctl .pp{text-align:center;font-weight:900;color:#fff;background:#9aa39e;border-radius:4px;padding:2px 0;font-size:12px}
.fsch-pctl .top .pp{background:#0A3B25}.fsch-pctl .good .pp{background:#3d7a5a}.fsch-pctl .mid .pp{background:#c9a43a}.fsch-pctl .low .pp{background:#c1440e}
.fsch-pctl .pn{font-size:11.5px;color:#767676;margin:10px 0 0}
@media (max-width:640px){.fsch-line .ax{font-size:21px}.fsch-line .ax.ht{font-size:19px}.fsch-line .gl{font-size:22px}.fsch-grid2{grid-template-columns:1fr}.fsch-zrow{grid-template-columns:1fr;gap:6px}.fsch-pctl .pr{grid-template-columns:1fr 1.2fr 48px 30px;gap:6px;font-size:12px}}
CSS;
}
