<?php
/**
 * FS Opta Hubs v1.1 (30 Nov 2026)
 *
 * Chart sections for the club hub and the player hub, from the Opta data the
 * footballsiam-data workflow "opta-data" writes (src/opta_data.py):
 *   club meta   fs_opta_club_json   Thai League 1 since 2010, Thai League 2
 *                                   since 2024/25, AFC Champions League games
 *   player meta fs_opta_player_json every season of the player's career and a
 *                                   match log (league and Asia), for every
 *                                   player on the site with a FotMob id
 * v1.1: Thai League 2 seasons (results, goals, points, squad from line-ups),
 * an Asia section on club pages, Thai League 1 and 2 in one history chart,
 * match-by-match table on player pages across competitions.
 * Simon, 30 Nov 2026: "very chart heavy with same charts for each club and
 * player we can build siam scout off these"; "for teams as far back as opta
 * has data for. for players for their whole career"; "take all labels off";
 * player data may go behind a paywall later.
 *
 * Club hub (FS Club Hub, not edited: its page output is wrapped):
 *   Analysis  season switch; key numbers; where the club ranks in the league
 *             on 25 measures; xG for and against by match; shot maps for and
 *             against; attacking sides; squad numbers
 *   Asia      AFC Champions League Elite / Two by season: record, results,
 *             for and against, matches, squad ratings
 *   History   league finish every season on record, T1 and T2, chart and table
 * Player hub (FS Player Hub, not edited):
 *   Career data  season and competition switch over the whole career:
 *             headline numbers, percentile bars (per 90 against the league),
 *             shot map, touch map; career trend charts; Thai League rating
 *             by match
 *   The player sections are premium-ready: fs_opta_premium_ok() decides who
 *   sees them (everyone for now; one line to change when the paywall comes).
 * Both hubs lose their "Data: ..." / source line.
 *
 * The two meta fields are registered for the REST API so the workflow can
 * write them; reading them back through the API is limited to editors, so the
 * premium data is not public through the API.
 *
 * Needs FS Charts v1 (snippet 237). Nothing shows until the workflow has run.
 */

if (!defined('ABSPATH')) return;
if (!defined('FS_OH_VER')) define('FS_OH_VER', '1.1.0');

/* ------------------------------------------------------------------ */
/* Meta registration                                                   */
/* ------------------------------------------------------------------ */

add_action('init', function () {
    $args = [
        'type' => 'string', 'single' => true, 'default' => '',
        'auth_callback' => function () { return current_user_can('edit_posts'); },
        'show_in_rest' => ['prepare_callback' => function ($v) { return current_user_can('edit_posts') ? $v : ''; }],
    ];
    register_post_meta('club', 'fs_opta_club_json', $args);
    register_post_meta('player', 'fs_opta_player_json', $args);
});

/** Who sees the premium player sections. Everyone until the paywall is switched on. */
function fs_opta_premium_ok() { return (bool) apply_filters('fs_opta_premium_ok', true); }

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */

function fs_oh_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function fs_oh_n($v, $d = 2) { return $v === null || $v === '' ? '–' : number_format((float) $v, $d); }

function fs_oh_sit($s) { return ['RegularPlay' => 'Open play', 'FastBreak' => 'Counter-attack', 'FromCorner' => 'Corner', 'SetPiece' => 'Set piece', 'FreeKick' => 'Free kick', 'Penalty' => 'Penalty', 'ThrowInSetPiece' => 'Throw-in'][$s] ?? 'Other'; }

/** Shot rows from the feed ([x, y, xg, goal, on, situation, body, minute, ...]) in the chart library's shape. */
function fs_oh_shots($rows, $side = 0) {
    $o = [];
    foreach ((array) $rows as $r) {
        $o[] = ['x' => (float) $r[0], 'y' => (float) $r[1], 'xg' => (float) $r[2], 'goal' => !empty($r[3]), 'on' => !empty($r[4]),
            'label' => fs_oh_sit($r[5] ?? ''), 'min' => $r[7] ?? '', 'player' => $r[9] ?? '', 'side' => $side];
    }
    return $o;
}

/** Touch grid (21 x 14 counts) back to points for fs_ch_touchmap. */
function fs_oh_touch_pts($grid) {
    $pts = [];
    if (!is_array($grid)) return $pts;
    foreach ($grid as $k => $n) {
        if (!$n) continue;
        $i = $k % 21; $j = intdiv($k, 21);
        for ($q = 0; $q < $n; $q++) $pts[] = [$i * 5 + 2.5, $j * (68 / 14) + 2.4];
    }
    return $pts;
}

/** League position by season, Thai League 1 above Thai League 2. $rows: [label, pos, size, tier]. */
function fs_oh_poschart($rows) {
    $W = 640; $H = 240; $L = 34; $R = 14; $T = 14; $B = 30;
    $n = count($rows);
    if ($n < 2) return '';
    $t1 = 16; $t2 = 0; $two = false;
    foreach ($rows as $r) { if ((int) ($r[3] ?? 1) === 2) { $two = true; $t2 = max($t2, (int) $r[2]); } else $t1 = max($t1, (int) $r[2]); }
    $max = $two ? $t1 + max($t2, 16) : $t1;
    $rank = function ($r) use ($t1) { return (int) $r[1] + ((int) ($r[3] ?? 1) === 2 ? $t1 : 0); };
    $X = function ($i) use ($L, $W, $R, $n) { return $L + ($W - $L - $R) * $i / ($n - 1); };
    $Y = function ($p) use ($T, $H, $B, $max) { return $T + ($H - $T - $B) * ($p - 1) / ($max - 1); };
    $o = '<svg class="fsch-line" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="League position by season">';
    $ticks = [[1, 1], [4, 4], [8, 8], [12, 12], [16, 16]];
    if ($two) { $ticks = [[1, 1], [8, 8], [$t1 + 1, 1], [$t1 + 8, 8], [$max, $max - $t1]]; }
    foreach ($ticks as [$p, $lab]) { if ($p > $max) continue; $y = $Y($p); $o .= '<line x1="' . $L . '" y1="' . fs_ch_n($y) . '" x2="' . ($W - $R) . '" y2="' . fs_ch_n($y) . '" stroke="#eee"/><text x="' . ($L - 6) . '" y="' . fs_ch_n($y + 4) . '" text-anchor="end" class="ax">' . $lab . '</text>'; }
    if ($two) {
        $yb = ($Y($t1) + $Y($t1 + 1)) / 2;
        $o .= '<line x1="' . $L . '" y1="' . fs_ch_n($yb) . '" x2="' . ($W - $R) . '" y2="' . fs_ch_n($yb) . '" stroke="#0A3B25" stroke-dasharray="5 4" opacity=".55"/>'
            . '<text x="' . ($W - $R - 4) . '" y="' . fs_ch_n($yb - 6) . '" text-anchor="end" class="ax">THAI LEAGUE 1</text>'
            . '<text x="' . ($W - $R - 4) . '" y="' . fs_ch_n($yb + 15) . '" text-anchor="end" class="ax">THAI LEAGUE 2</text>';
    }
    $o .= '<rect x="' . $L . '" y="' . fs_ch_n($Y(1) - 3) . '" width="' . ($W - $L - $R) . '" height="6" fill="#e3c567" opacity=".25"/>';
    $d = '';
    foreach ($rows as $i => $r) $d .= ($i ? 'L' : 'M') . fs_ch_n($X($i)) . ' ' . fs_ch_n($Y($rank($r)));
    $o .= '<path d="' . $d . '" fill="none" stroke="#0A3B25" stroke-width="2.6" stroke-linejoin="round"/>';
    $every = max(1, (int) ceil($n / 9));
    foreach ($rows as $i => $r) {
        $top = (int) $r[1] === 1; $low = (int) ($r[3] ?? 1) === 2;
        $o .= '<circle cx="' . fs_ch_n($X($i)) . '" cy="' . fs_ch_n($Y($rank($r))) . '" r="' . ($top ? 6 : 4) . '" fill="' . ($top ? '#e3c567' : ($low ? '#dfe5e1' : '#fff')) . '" stroke="#0A3B25" stroke-width="2"><title>' . fs_oh_e($r[0] . ': ' . $r[1] . ord_suffix_fs((int) $r[1]) . ($low ? ', Thai League 2' : '')) . '</title></circle>';
        if ($i % $every === 0 || $i === $n - 1) $o .= '<text x="' . fs_ch_n($X($i)) . '" y="' . ($H - 10) . '" text-anchor="middle" class="ax">' . fs_oh_e(fs_oh_slab($r[0])) . '</text>';
    }
    return $o . '</svg>';
}

/** "2025/2026" -> "25/26"; "2020" stays. */
function fs_oh_slab($s) { return preg_replace('#^(\d{2})(\d{2})/(\d{2})(\d{2})$#', '$2/$4', (string) $s); }

/** For-and-against split bars. $rows: [label, for, against, decimals, suffix]. */
function fs_oh_vs($rows, $names = ['For', 'Against']) {
    $o = '<div class="fsoh-vs"><div class="hd"><span>' . fs_oh_e($names[0]) . '</span><span class="a">' . fs_oh_e($names[1]) . '</span></div>';
    foreach ($rows as $r) {
        [$lab, $f, $a] = $r; $dec = $r[3] ?? 1; $suf = $r[4] ?? '';
        if ($f === null && $a === null) continue;
        $tot = (float) $f + (float) $a; $p = $tot > 0 ? round(100 * (float) $f / $tot) : 50;
        $o .= '<div class="r"><div class="l"><b>' . fs_oh_n($f, $dec) . $suf . '</b><span>' . fs_oh_e($lab) . '</span><b class="a">' . fs_oh_n($a, $dec) . $suf . '</b></div>'
            . '<div class="b"><i style="width:' . $p . '%"></i></div></div>';
    }
    return $o . '</div>';
}

/** Results strip: W/D/L chips, oldest left. */
function fs_oh_form($matches) {
    $o = '<div class="fsoh-form">';
    foreach ($matches as $m) {
        if (!isset($m['gf'], $m['ga'])) continue;
        $c = $m['gf'] > $m['ga'] ? 'w' : ($m['gf'] < $m['ga'] ? 'l' : 'd');
        $o .= '<span class="fr' . $c . '" title="' . fs_oh_e(($m['h'] ? 'v ' : 'at ') . $m['opp'] . ' ' . $m['gf'] . '-' . $m['ga'] . ', ' . $m['d']) . '">' . strtoupper($c) . '</span>';
    }
    return $o . '</div>';
}

/** Match list: date, opponent, score, and xG where there is one. */
function fs_oh_matchlist($matches, $xg = true) {
    $o = '<div class="fsoh-scroll"><table class="fsoh-t"><thead><tr><th class="c">Date</th><th class="c">Opponent</th><th>Score</th>' . ($xg ? '<th>xG</th><th>xGA</th><th>Poss</th>' : '') . '</tr></thead><tbody>';
    foreach (array_reverse($matches) as $m) {
        $res = $m['gf'] > $m['ga'] ? 'w' : ($m['gf'] < $m['ga'] ? 'l' : 'd');
        $o .= '<tr><td class="c">' . fs_oh_e(date('j M Y', strtotime($m['d']))) . '</td><td class="c">' . ($m['h'] ? '' : '<small>at</small> ') . fs_oh_e($m['opp']) . '</td><td><span class="fsoh-res fr' . $res . '">' . (int) $m['gf'] . '–' . (int) $m['ga'] . '</span></td>'
            . ($xg ? '<td>' . fs_oh_n($m['xg'] ?? null) . '</td><td>' . fs_oh_n($m['o_xg'] ?? null) . '</td><td>' . (isset($m['poss']) ? round($m['poss']) . '%' : '–') . '</td>' : '') . '</tr>';
    }
    return $o . '</tbody></table></div>';
}

/** Squad table. $full: Opta columns (xG, xA, rating); otherwise line-up numbers and cards. */
function fs_oh_squad($squad, $sub, $full = true) {
    $o = '<div class="fsch-card"><h4>Squad numbers <small>' . fs_oh_e($sub) . ' · tap a column to sort</small></h4><div class="fsoh-scroll"><table class="fsoh-t fsoh-sort"><thead><tr>'
        . '<th class="c" data-s="t">Player</th><th data-s="t">Pos</th><th data-s="n">Apps</th><th data-s="n">Starts</th><th data-s="n">Min</th><th data-s="n">G</th>'
        . ($full ? '<th data-s="n">A</th><th data-s="n">xG</th><th data-s="n">xA</th><th data-s="n">Rating</th>' : '<th data-s="n">YC</th><th data-s="n">RC</th>') . '</tr></thead><tbody>';
    foreach ($squad as $p) {
        $o .= '<tr><td class="c">' . fs_oh_e($p['name']) . '</td><td>' . fs_oh_e($p['pos']) . '</td><td>' . (int) $p['apps'] . '</td><td>' . (int) $p['xi'] . '</td><td>' . (int) $p['min'] . '</td><td>' . (int) $p['g'] . '</td>'
            . ($full ? '<td>' . (int) $p['a'] . '</td><td>' . fs_oh_n($p['xg']) . '</td><td>' . fs_oh_n($p['xa']) . '</td><td>' . fs_oh_n($p['r']) . '</td>'
                     : '<td>' . (int) ($p['yc'] ?? 0) . '</td><td>' . (int) ($p['rc'] ?? 0) . '</td>') . '</tr>';
    }
    return $o . '</tbody></table></div></div>';
}

/** Played, won, drawn, lost, goals from a match list. */
function fs_oh_record($m) {
    $w = $d = $l = $gf = $ga = 0;
    foreach ($m as $x) { $gf += (int) $x['gf']; $ga += (int) $x['ga']; if ($x['gf'] > $x['ga']) $w++; elseif ($x['gf'] < $x['ga']) $l++; else $d++; }
    return ['p' => count($m), 'w' => $w, 'd' => $d, 'l' => $l, 'gf' => $gf, 'ga' => $ga];
}

function fs_oh_card($title, $sub, $body) {
    return '<div class="fsch-card"><h4>' . fs_oh_e($title) . ($sub !== '' ? ' <small>' . fs_oh_e($sub) . '</small>' : '') . '</h4>' . $body . '</div>';
}

function fs_oh_switch($name, $opts, $on) {
    $o = '<div class="fsoh-sw" data-sw="' . fs_oh_e($name) . '">';
    foreach ($opts as $k => $lab) $o .= '<button type="button" data-k="' . fs_oh_e($k) . '"' . ($k === $on ? ' class="on"' : '') . '>' . fs_oh_e($lab) . '</button>';
    return $o . '</div>';
}

/* ------------------------------------------------------------------ */
/* Club sections                                                       */
/* ------------------------------------------------------------------ */

function fs_oh_club_html($cid, $clubName) {
    $d = json_decode((string) get_post_meta($cid, 'fs_opta_club_json', true), true);
    if (!is_array($d) || (empty($d['seasons']) && empty($d['history']) && empty($d['asia']))) return ['', '', ''];
    $seasons = $d['seasons'] ?? [];
    uksort($seasons, function ($a, $b) { return strcmp(substr($b, 0, 4), substr($a, 0, 4)); });
    $first = array_key_first($seasons);
    $labels = [
        'gf' => 'Goals', 'ga' => 'Goals conceded', 'xg' => 'xG', 'o_xg' => 'xG against', 'npxg' => 'Non-penalty xG', 'xg_sp' => 'Set-piece xG',
        'sh' => 'Shots', 'o_sh' => 'Shots against', 'sot' => 'Shots on target', 'bc' => 'Big chances', 'box_t' => 'Touches in the box',
        'poss' => 'Possession', 'pas' => 'Passes', 'pas_opp' => 'Passes in the opposition half', 'lb' => 'Accurate long balls',
        'crs' => 'Accurate crosses', 'ppda' => 'Pressing (passes allowed per defensive action)', 'tkl' => 'Tackles', 'int' => 'Interceptions',
        'aer' => 'Aerial duels won', 'duel' => 'Duels won', 'sav' => 'Saves', 'cor' => 'Corners', 'fls' => 'Fouls', 'yc' => 'Yellow cards',
    ];
    $groups = ['Attack' => ['gf', 'xg', 'npxg', 'xg_sp', 'sh', 'sot', 'bc', 'box_t'], 'Defence' => ['ga', 'o_xg', 'o_sh', 'ppda', 'tkl', 'int', 'aer', 'duel', 'sav'],
        'Possession' => ['poss', 'pas', 'pas_opp', 'lb', 'crs', 'cor'], 'Discipline' => ['fls', 'yc']];
    $tiers = [];
    foreach ($seasons as $S) $tiers[(int) ($S['tier'] ?? 1)] = 1;

    $a = '';
    if ($seasons) {
        $opts = [];
        foreach ($seasons as $s => $S) $opts[$s] = count($tiers) > 1 ? $s . ' · ' . ((int) ($S['tier'] ?? 1) === 2 ? 'T2' : 'T1') : $s;
        $a = '<section class="fsh-sec" id="fsh-opta"><h2 class="fsh-h2">Analysis</h2><div class="fsh-rule"></div>'
            . '<p class="fsh-sub">League games, per game. Pick a season.</p>' . fs_oh_switch('club-season', $opts, $first);
    }
    foreach ($seasons as $s => $S) {
        $comp = $S['comp'] ?? 'Thai League 1';
        $m = $S['matches'] ?? [];
        $o = '<div class="fsoh-pane' . ($s === $first ? ' on' : '') . '" data-pane="club-season" data-k="' . fs_oh_e($s) . '">';
        if (!empty($S['lite'])) {
            // Thai League 2: results, goals and line-ups
            $rec = fs_oh_record($m);
            $o .= '<p class="fsoh-note">' . fs_oh_e($comp . ', ' . $s) . '.</p><div class="fsoh-tiles">'
                . '<div class="t"><b>' . $rec['p'] . '</b><span>Played</span></div>'
                . '<div class="t"><b>' . $rec['w'] . '–' . $rec['d'] . '–' . $rec['l'] . '</b><span>Won–drawn–lost</span></div>'
                . '<div class="t"><b>' . $rec['gf'] . '</b><span>Goals</span><em>' . ($rec['p'] ? fs_oh_n($rec['gf'] / $rec['p']) : '–') . ' a game</em></div>'
                . '<div class="t"><b>' . $rec['ga'] . '</b><span>Conceded</span><em>' . ($rec['p'] ? fs_oh_n($rec['ga'] / $rec['p']) : '–') . ' a game</em></div>'
                . '<div class="t"><b>' . ($rec['p'] ? round(100 * $rec['w'] / $rec['p']) : 0) . '%</b><span>Win rate</span></div></div>';
            if ($m) {
                $f = []; $ag = []; $pts = []; $run = 0;
                foreach ($m as $x) {
                    $lab = ($x['h'] ? '' : '@') . mb_substr($x['opp'], 0, 3);
                    $f[] = [$lab, (float) $x['gf']]; $ag[] = [$lab, (float) $x['ga']];
                    $run += $x['gf'] > $x['ga'] ? 3 : ($x['gf'] == $x['ga'] ? 1 : 0); $pts[] = [$lab, $run];
                }
                $o .= fs_oh_card('Results', 'in order played, oldest first', fs_oh_form($m));
                $o .= fs_oh_card('Goals by match', 'scored and conceded', fs_ch_line([['Scored', '#0A3B25', $f], ['Conceded', '#b98f1c', $ag]], ['min' => 0, 'fmt' => 0])
                    . fs_ch_legend([['Scored', '#0A3B25'], ['Conceded', '#b98f1c']]));
                $o .= fs_oh_card('Points through the season', 'running total', fs_ch_line([['Points', '#0A3B25', $pts]], ['min' => 0, 'fmt' => 0]));
            }
            if (!empty($S['squad'])) $o .= fs_oh_squad($S['squad'], $comp, false);
            $a .= $o . '</div>';
            continue;
        }
        $av = $S['avg'] ?? []; $rk = $S['ranks'] ?? [];
        // key numbers
        $tiles = [['xg', 'xG for'], ['o_xg', 'xG against'], ['poss', 'Possession'], ['sh', 'Shots'], ['ppda', 'PPDA'], ['gf', 'Goals']];
        $o .= '<div class="fsoh-tiles">';
        foreach ($tiles as $t) {
            if (!isset($av[$t[0]])) continue;
            $v = $t[0] === 'poss' ? round($av[$t[0]]) . '%' : fs_oh_n($av[$t[0]], $t[0] === 'sh' ? 1 : 2);
            $r = $rk[$t[0]] ?? null;
            $o .= '<div class="t"><b>' . fs_oh_e($v) . '</b><span>' . fs_oh_e($t[1]) . '</span>' . ($r ? '<em>' . (int) $r[1] . ' of ' . (int) $r[2] . '</em>' : '') . '</div>';
        }
        $o .= '</div>';
        // league ranks as percentile bars
        $rows = [];
        foreach ($groups as $g => $keys) foreach ($keys as $k) {
            if (empty($rk[$k])) continue;
            [$v, $r, $n] = $rk[$k];
            $p = $n > 1 ? round(100 * ($n - $r) / ($n - 1)) : null;
            $val = $k === 'poss' ? round($v) . '%' : fs_oh_n($v, in_array($k, ['sh', 'o_sh', 'pas', 'pas_opp', 'tkl', 'int', 'aer', 'duel', 'cor', 'fls', 'box_t'], true) ? 1 : 2);
            $rows[] = [$labels[$k] . ' · ' . $r . ord_suffix_fs($r), $val, $p, $g];
        }
        if ($rows) $o .= fs_oh_card('Where they rank', 'per game against the rest of the league · right is better', fs_ch_pctl($rows, 'Bars show the league rank turned into a 0–100 scale: 100 is best in the league.'));
        // xG by match
        if ($m && isset($m[0]['xg'])) {
            $f = []; $ag = [];
            foreach ($m as $x) { $lab = ($x['h'] ? '' : '@') . mb_substr($x['opp'], 0, 3); $f[] = [$lab, $x['xg'] ?? null]; $ag[] = [$lab, $x['o_xg'] ?? null]; }
            $o .= fs_oh_card('xG by match', 'for and against, in order played', fs_ch_line([['For', '#0A3B25', $f], ['Against', '#b98f1c', $ag]], ['min' => 0, 'fmt' => 2])
                . fs_ch_legend([['xG for', '#0A3B25'], ['xG against', '#b98f1c']]));
        }
        // shot maps
        if (!empty($S['shots']) || !empty($S['shots_against'])) {
            $o .= fs_oh_card('Shot maps', 'every shot this season · bigger circle, better chance · black ring = goal',
                '<div class="fsch-grid2"><div><div class="fsoh-cap">For</div>' . fs_ch_shotmap_half(fs_oh_shots($S['shots'] ?? []), '#0A3B25') . '</div>'
                . '<div><div class="fsoh-cap a">Against</div>' . fs_ch_shotmap_half(fs_oh_shots($S['shots_against'] ?? []), '#b98f1c') . '</div></div>');
        }
        if (!empty($S['zones'])) $o .= fs_oh_card('Where they attack', 'average share down each side', fs_ch_zones($S['zones'], null, [$clubName, '']));
        if (!empty($S['squad'])) $o .= fs_oh_squad($S['squad'], $comp, true);
        $a .= $o . '</div>';
    }
    if ($a !== '') $a .= '</section>';

    // Asia: AFC Champions League Elite and Two
    $x = '';
    $asia = $d['asia'] ?? [];
    if ($asia) {
        uasort($asia, function ($p, $q) { return strcmp(substr($q['s'], 0, 4), substr($p['s'], 0, 4)) ?: strcmp($p['comp'], $q['comp']); });
        $afirst = array_key_first($asia);
        $opts = [];
        foreach ($asia as $k => $A) $opts[$k] = $A['s'] . ' · ' . str_replace('AFC Champions League ', 'ACL ', $A['comp']);
        $x = '<section class="fsh-sec" id="fsh-asia"><h2 class="fsh-h2">Asia</h2><div class="fsh-rule"></div>'
            . '<p class="fsh-sub">AFC Champions League games. Pick a season.</p>' . fs_oh_switch('club-asia', $opts, $afirst);
        foreach ($asia as $k => $A) {
            $m = $A['matches'] ?? []; $av = $A['avg'] ?? []; $rec = fs_oh_record($m);
            $o = '<div class="fsoh-pane' . ($k === $afirst ? ' on' : '') . '" data-pane="club-asia" data-k="' . fs_oh_e($k) . '">'
                . '<p class="fsoh-note">' . fs_oh_e($A['comp'] . ', ' . $A['s']) . '.</p><div class="fsoh-tiles">'
                . '<div class="t"><b>' . $rec['p'] . '</b><span>Played</span></div>'
                . '<div class="t"><b>' . $rec['w'] . '–' . $rec['d'] . '–' . $rec['l'] . '</b><span>Won–drawn–lost</span></div>'
                . '<div class="t"><b>' . $rec['gf'] . '–' . $rec['ga'] . '</b><span>Goals</span></div>'
                . (isset($av['xg']) ? '<div class="t"><b>' . fs_oh_n($av['xg']) . '</b><span>xG a game</span></div><div class="t"><b>' . fs_oh_n($av['o_xg'] ?? null) . '</b><span>xG against</span></div>' : '')
                . '</div>';
            if ($m) $o .= fs_oh_card('Results', 'in order played, oldest first', fs_oh_form($m));
            $vs = [];
            foreach ([['Goals', 'gf', 'ga', 2], ['xG', 'xg', 'o_xg', 2], ['Shots', 'sh', 'o_sh', 1], ['On target', 'sot', 'o_sot', 1], ['Big chances', 'bc', 'o_bc', 1],
                      ['Possession', 'poss', 'o_poss', 0, '%'], ['Passes', 'pas', 'o_pas', 0], ['Touches in the box', 'box_t', 'o_box_t', 1], ['Corners', 'cor', 'o_cor', 1]] as $r) {
                if (!isset($av[$r[1]]) && !isset($av[$r[2]])) continue;
                $vs[] = [$r[0], $av[$r[1]] ?? null, $av[$r[2]] ?? null, $r[3], $r[4] ?? ''];
            }
            if (count($vs) > 2) $o .= fs_oh_card('For and against', 'per game', fs_oh_vs($vs, [$clubName, 'Opponents']));
            if ($m) $o .= '<div class="fsch-card"><h4>Matches</h4>' . fs_oh_matchlist($m, isset($m[0]['xg'])) . '</div>';
            if (!empty($A['squad'])) $o .= fs_oh_squad($A['squad'], $A['comp'], true);
            $x .= $o . '</div>';
        }
        $x .= '</section>';
    }

    // history
    $h = '';
    if (!empty($d['history'])) {
        $hist = $d['history'];
        usort($hist, function ($p, $q) { return strcmp(substr($p['s'], 0, 4), substr($q['s'], 0, 4)) ?: ((int) ($p['tier'] ?? 1) - (int) ($q['tier'] ?? 1)); });
        $two = false; foreach ($hist as $r) if ((int) ($r['tier'] ?? 1) === 2) $two = true;
        $rows = array_map(function ($r) { return [$r['s'], (int) $r['pos'], (int) $r['n'], (int) ($r['tier'] ?? 1)]; }, $hist);
        $sub = $two ? 'League finish every season on record, Thai League 1 and Thai League 2.' : 'Thai League 1 finish in every top-flight season since ' . $hist[0]['s'] . '.';
        $h = '<section class="fsh-sec" id="fsh-history"><h2 class="fsh-h2">History</h2><div class="fsh-rule"></div>'
            . '<p class="fsh-sub">' . fs_oh_e($sub) . '</p>'
            . (count($rows) >= 2 ? fs_oh_card('League position', 'gold dot = champions' . ($two ? ' · grey dot = Thai League 2' : ''), fs_oh_poschart($rows)) : '')
            . '<div class="fsch-card"><div class="fsoh-scroll"><table class="fsoh-t"><thead><tr><th class="c">Season</th>' . ($two ? '<th>League</th>' : '') . '<th>Pos</th><th>P</th><th>W</th><th>D</th><th>L</th><th>GF</th><th>GA</th><th>Pts</th></tr></thead><tbody>';
        foreach (array_reverse($hist) as $r) {
            $h .= '<tr' . ((int) $r['pos'] === 1 ? ' class="champ"' : '') . '><td class="c">' . fs_oh_e($r['s']) . '</td>' . ($two ? '<td>' . ((int) ($r['tier'] ?? 1) === 2 ? 'T2' : 'T1') . '</td>' : '')
                . '<td><b>' . (int) $r['pos'] . '</b></td><td>' . (int) $r['p'] . '</td><td>' . (int) $r['w'] . '</td><td>' . (int) $r['d'] . '</td><td>' . (int) $r['l'] . '</td><td>' . (int) $r['gf'] . '</td><td>' . (int) $r['ga'] . '</td><td><b>' . (int) $r['pts'] . '</b></td></tr>';
        }
        $h .= '</tbody></table></div></div></section>';
    }
    return [$a, $x, $h];
}

function ord_suffix_fs($n) { $n = (int) $n; $s = ['th', 'st', 'nd', 'rd']; $v = $n % 100; return $s[($v - 20) % 10] ?? $s[$v] ?? $s[0]; }

/* ------------------------------------------------------------------ */
/* Player sections                                                     */
/* ------------------------------------------------------------------ */

function fs_oh_player_html($pid) {
    $d = json_decode((string) get_post_meta($pid, 'fs_opta_player_json', true), true);
    if (!is_array($d) || (empty($d['seasons']) && empty($d['tl']) && empty($d['log']))) return '';
    if (!fs_opta_premium_ok()) {
        return '<section class="fsp-sec" id="fsp-opta"><h2 class="fsp-h2">Career data</h2><div class="fsoh-lock">'
            . '<b>Full career data</b><span>Percentiles, shot maps, touch maps and season-by-season trends for every season of this player\'s career.</span></div></section>';
    }
    $S = $d['seasons'] ?? [];
    $o = '<section class="fsp-sec" id="fsp-opta"><h2 class="fsp-h2">Career data</h2><div class="fsoh-rule"></div>';
    if ($S) {
        $opts = [];
        foreach ($S as $i => $s) $opts['s' . $i] = $s['s'] . ' · ' . $s['comp'];
        $o .= '<p class="fsoh-note">Every season and competition with full data. Pick one.</p><div class="fsoh-select"><select data-sel="pl-season">';
        foreach ($opts as $k => $lab) $o .= '<option value="' . fs_oh_e($k) . '">' . fs_oh_e($lab) . '</option>';
        $o .= '</select></div>';
        foreach ($S as $i => $s) {
            $p = '<div class="fsoh-pane' . ($i === 0 ? ' on' : '') . '" data-pane="pl-season" data-k="s' . $i . '">';
            $top = $s['top'] ?? [];
            $p .= '<div class="fsoh-tiles">';
            foreach (['Matches', 'Minutes', 'Goals', 'Assists', 'Rating'] as $k) if (isset($top[$k])) $p .= '<div class="t"><b>' . fs_oh_e($top[$k][0]) . '</b><span>' . fs_oh_e($k) . '</span>' . ($top[$k][1] !== null && $k !== 'Matches' && $k !== 'Minutes' ? '<em>' . (int) $top[$k][1] . ord_suffix_fs((int) $top[$k][1]) . ' percentile</em>' : '') . '</div>';
            $p .= '</div>';
            $rows = [];
            foreach ($s['groups'] ?? [] as $g) foreach ($g['i'] as $it) {
                if ($it[3] === null) continue;
                $val = $it[2] !== null && !preg_match('/%|accuracy|success rate/i', $it[0]) ? number_format((float) $it[2], 2) . ' /90' : (string) $it[1];
                $rows[] = [$it[0], $val, $it[3], $g['g']];
            }
            if ($rows) $p .= fs_oh_card('Against the league', 'per 90 minutes, percentile among players in the same competition', fs_ch_pctl($rows));
            $maps = '';
            if (!empty($s['shots'])) $maps .= '<div><div class="fsoh-cap">Shots</div>' . fs_ch_shotmap_half(fs_oh_shots($s['shots']), '#0A3B25') . '</div>';
            if (!empty($s['touch'])) $maps .= '<div><div class="fsoh-cap">Touches <small>attacking right</small></div>' . fs_ch_touchmap(fs_oh_touch_pts($s['touch']), '#0A3B25') . '</div>';
            if ($maps) $p .= fs_oh_card('Maps', 'bigger circle, better chance · black ring = goal · darker = more touches', '<div class="fsch-grid2">' . $maps . '</div>');
            $o .= $p . '</div>';
        }
        // career trends, league seasons only (cups are too small a sample)
        $lg = array_values(array_filter($S, function ($s) { return !preg_match('/cup|championship|games|friendl|qualif|league two|elite|asian cup/i', $s['comp']); }));
        $lg = array_reverse($lg);
        if (count($lg) >= 2) {
            $find = function ($s, $title) { foreach ($s['groups'] ?? [] as $g) foreach ($g['i'] as $it) if ($it[0] === $title) return $it[2]; return null; };
            $lab = function ($s) { return preg_replace('#^(\d{2})(\d{2})/(\d{2})(\d{2})$#', '$2/$4', $s['s']); };
            $ga = []; $xg = []; $rt = [];
            foreach ($lg as $s) {
                $g = $find($s, 'Goals'); $a = $find($s, 'Assists');
                $ga[] = [$lab($s), $g !== null || $a !== null ? round((float) $g + (float) $a, 2) : null];
                $xg[] = [$lab($s), ($x = $find($s, 'xG')) !== null ? ($x + (float) $find($s, 'xA')) : null];
                $rt[] = [$lab($s), isset($s['top']['Rating'][0]) ? (float) $s['top']['Rating'][0] : null];
            }
            $o .= fs_oh_card('Career trend', 'league seasons · per 90 minutes', fs_ch_line([['Goals + assists', '#0A3B25', $ga], ['xG + xA', '#b98f1c', $xg]], ['min' => 0, 'fmt' => 2])
                . fs_ch_legend([['Goals + assists per 90', '#0A3B25'], ['xG + xA per 90', '#b98f1c']]));
            $o .= fs_oh_card('Average rating by season', 'league seasons', fs_ch_line([['Rating', '#0A3B25', $rt]], ['min' => 6, 'max' => 8, 'ref' => 7, 'fmt' => 1]));
        }
    }
    // match by match: the latest season in the log, every competition
    $lg = $d['log'] ?? ($d['tl'] ?? []);
    if ($lg) {
        $comps = ['T1' => 'Thai League 1', 'T2' => 'Thai League 2', 'ACLE' => 'ACL Elite', 'ACL2' => 'ACL Two'];
        $last = end($lg); $cur = $last['s'] ?? '';
        $yr = substr($cur, 0, 4);
        $rows = array_values(array_filter($lg, function ($r) use ($yr) { return substr($r['s'] ?? '', 0, 4) === $yr; }));
        $rated = array_values(array_filter($rows, function ($r) { return isset($r['r']); }));
        if (count($rated) >= 2) {
            $pts = array_map(function ($r) { return [($r['h'] ? '' : '@') . mb_substr($r['opp'], 0, 3), (float) $r['r']]; }, $rated);
            $o .= fs_oh_card('Rating by match', $cur, fs_ch_line([['Rating', '#0A3B25', $pts]], ['min' => 5, 'max' => 9, 'ref' => 7, 'fmt' => 1]));
        }
        if ($rows) {
            $t = '<div class="fsoh-scroll"><table class="fsoh-t"><thead><tr><th class="c">Date</th><th>Comp</th><th class="c">Opponent</th><th>Started</th><th>Min</th><th>G</th><th>A</th><th>Rating</th></tr></thead><tbody>';
            foreach (array_reverse($rows) as $r) {
                $t .= '<tr><td class="c">' . fs_oh_e(date('j M', strtotime($r['d']))) . '</td><td>' . fs_oh_e($comps[$r['c'] ?? 'T1'] ?? ($r['c'] ?? '')) . '</td><td class="c">' . ($r['h'] ? '' : '<small>at</small> ') . fs_oh_e($r['opp'])
                    . '</td><td>' . (!empty($r['xi']) ? 'Yes' : 'Sub') . '</td><td>' . (int) $r['min'] . '</td><td>' . (int) ($r['g'] ?? 0) . '</td><td>' . (isset($r['a']) ? (int) $r['a'] : '–') . '</td><td>' . (isset($r['r']) ? '<span class="rtg">' . fs_oh_n($r['r'], 1) . '</span>' : '–') . '</td></tr>';
            }
            $o .= '<div class="fsch-card"><h4>Match by match <small>' . fs_oh_e($cur) . ', league and Asia</small></h4>' . $t . '</tbody></table></div></div>';
        }
    }
    return $o . '</section>';
}

/* ------------------------------------------------------------------ */
/* Wrapping the hubs                                                   */
/* ------------------------------------------------------------------ */

function fs_oh_transform($html, $type, $id) {
    if ($type === 'club' && strpos($html, 'class="fsh-nav"') !== false) {
        $html = preg_replace('#<div class="fsh-src">.*?</div>#s', '', $html);
        if (!function_exists('fs_ch_css')) return $html;
        [$a, $x, $h] = fs_oh_club_html($id, html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8'));
        if ($a === '' && $x === '' && $h === '') return $html;
        $nav = ($a !== '' ? '<a href="#fsh-opta">Analysis</a>' : '') . ($x !== '' ? '<a href="#fsh-asia">Asia</a>' : '') . ($h !== '' ? '<a href="#fsh-history">History</a>' : '');
        $html = preg_replace('#(<a href="\#fsh-team">[^<]*</a>)#', '$1' . $nav, $html, 1);
        $html = str_replace('<section class="fsh-sec" id="fsh-matches">', $a . $x . $h . '<section class="fsh-sec" id="fsh-matches">', $html);
    }
    if ($type === 'player' && strpos($html, 'class="fsp-nav"') !== false) {
        $html = preg_replace('#<div class="fsp-src">.*?</div>#s', '', $html);
        if (!function_exists('fs_ch_css')) return $html;
        $p = fs_oh_player_html($id);
        if ($p === '') return $html;
        $html = preg_replace('#(<a href="\#fsp-season">[^<]*</a>)#', '$1<a href="#fsp-opta">Career data</a>', $html, 1);
        if (strpos($html, '<section class="fsp-sec" id="fsp-log">') !== false) $html = str_replace('<section class="fsp-sec" id="fsp-log">', $p . '<section class="fsp-sec" id="fsp-log">', $html);
        elseif (strpos($html, '<section class="fsp-sec" id="fsp-career">') !== false) $html = str_replace('<section class="fsp-sec" id="fsp-career">', $p . '<section class="fsp-sec" id="fsp-career">', $html);
    }
    if (strpos($html, '</head>') !== false && preg_match('#id="(fsh-opta|fsh-asia|fsh-history|fsp-opta)"#', $html)) {
        $html = str_replace('</head>', '<style id="fsoh-css">' . fs_ch_css() . fs_oh_css() . '</style></head>', $html);
        $html = str_replace('</body>', '<script id="fsoh-js">' . fs_oh_js() . '</script></body>', $html);
    }
    return $html;
}

// The hubs take the page over at template_include 999 (echo, then exit), so a
// buffer opened just before them catches the whole page.
add_filter('template_include', function ($tpl) {
    if (is_admin() || isset($_GET['fs_oldclub']) || isset($_GET['fs_oldplayer'])) return $tpl;
    if (is_singular('club')) { $id = get_queried_object_id(); ob_start(function ($h) use ($id) { return fs_oh_transform($h, 'club', $id); }); }
    elseif (is_singular('player')) { $id = get_queried_object_id(); ob_start(function ($h) use ($id) { return fs_oh_transform($h, 'player', $id); }); }
    return $tpl;
}, 998);

function fs_oh_css() {
    return <<<'CSS'
.fsoh-sw{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 14px}
.fsoh-sw button{font:900 11px Lato,sans-serif;letter-spacing:.6px;padding:8px 13px;border-radius:16px;border:1px solid #d6dcd8;background:#fff;color:#0A3B25;cursor:pointer}
.fsoh-sw button.on{background:#0A3B25;color:#fff;border-color:#0A3B25;box-shadow:inset 0 -2px 0 #e3c567}
.fsoh-select select{font:700 14px Lato,sans-serif;padding:10px 12px;border:1px solid #0A3B25;border-radius:6px;background:#fff;color:#111;margin:0 0 14px;max-width:100%}
.fsoh-pane{display:none}.fsoh-pane.on{display:block}
.fsoh-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px;margin:0 0 14px}
.fsoh-tiles .t{background:#f4f6f5;border-top:3px solid #0A3B25;border-radius:8px;padding:10px 12px}
.fsoh-tiles b{display:block;font:900 22px Lato,sans-serif;color:#0A3B25;line-height:1.1}
.fsoh-tiles span{display:block;font:900 10.5px Lato,sans-serif;letter-spacing:.8px;text-transform:uppercase;color:#555;margin-top:3px}
.fsoh-tiles em{display:inline-block;font:900 10.5px Lato,sans-serif;font-style:normal;color:#6b5a12;background:#fdf8ea;border:1px solid #e3c567;border-radius:10px;padding:1px 7px;margin-top:6px}
.fsoh-cap{font:900 12px Lato,sans-serif;text-transform:uppercase;letter-spacing:.6px;color:#0A3B25;text-align:center;margin-bottom:6px}
.fsoh-cap.a{color:#b98f1c}.fsoh-cap small{font-weight:700;color:#767676;text-transform:none;letter-spacing:0}
.fsoh-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}
table.fsoh-t{width:100%;border-collapse:collapse;font:13px Lato,sans-serif;margin:0}
table.fsoh-t th{background:#0A3B25;color:#fff;font-size:10.5px;font-weight:900;letter-spacing:.5px;text-transform:uppercase;padding:8px 6px;text-align:center;white-space:nowrap;border:0}
table.fsoh-t th[data-s]{cursor:pointer}
table.fsoh-t th.s-d:after{content:' ▼';color:#e3c567;font-size:8px}table.fsoh-t th.s-a:after{content:' ▲';color:#e3c567;font-size:8px}
table.fsoh-t td{padding:7px 6px;text-align:center;border:0;border-bottom:1px solid #eee;white-space:nowrap}
table.fsoh-t tbody tr:nth-child(even) td{background:#f9f9f9}
table.fsoh-t .c{text-align:left}
table.fsoh-t tr.champ td{background:#fdf8ea!important}
.fsoh-rule{height:3px;width:60px;background:#e3c567;margin:6px 0 14px}
.fsoh-note{font:13px Lato,sans-serif;color:#767676;margin:0 0 8px}
.fsoh-vs .hd{display:flex;justify-content:space-between;font:900 11px Lato,sans-serif;letter-spacing:.6px;text-transform:uppercase;color:#0A3B25;margin-bottom:6px}.fsoh-vs .hd .a{color:#b98f1c}
.fsoh-vs .r{margin:0 0 9px}.fsoh-vs .l{display:flex;justify-content:space-between;align-items:baseline;font:13px Lato,sans-serif;color:#555}
.fsoh-vs .l b{font-weight:900;color:#0A3B25;min-width:48px}.fsoh-vs .l b.a{color:#8a6a12;text-align:right}
.fsoh-vs .b{height:7px;border-radius:4px;background:#e3c567;overflow:hidden;margin-top:3px}.fsoh-vs .b i{display:block;height:100%;background:#0A3B25}
.fsoh-form{display:flex;flex-wrap:wrap;gap:4px}.fsoh-form span{width:24px;height:24px;border-radius:4px;font:900 11px/24px Lato,sans-serif;text-align:center;color:#fff}
.fsoh-form .frw,.fsoh-res.frw{background:#0A3B25}.fsoh-form .frd,.fsoh-res.frd{background:#9aa5a0}.fsoh-form .frl,.fsoh-res.frl{background:#c0392b}
.fsoh-res{display:inline-block;color:#fff;font-weight:900;border-radius:4px;padding:1px 7px}
table.fsoh-t small{color:#767676}
table.fsoh-t .rtg{display:inline-block;background:#0A3B25;color:#fff;font-weight:900;border-radius:4px;padding:1px 6px}
.fsoh-lock{border:2px solid #e3c567;border-radius:10px;background:#fdf8ea;padding:18px;font-family:Lato,sans-serif}
.fsoh-lock b{display:block;font-size:16px;color:#0A3B25;margin-bottom:4px}.fsoh-lock span{color:#555;font-size:14px}
CSS;
}

function fs_oh_js() {
    return <<<'JS'
(function(){
function show(name, k){ document.querySelectorAll('.fsoh-pane[data-pane="' + name + '"]').forEach(function(p){ p.classList.toggle('on', p.getAttribute('data-k') === k); }); }
document.addEventListener('click', function(e){
  var b = e.target.closest('.fsoh-sw button[data-k]');
  if (b) { var sw = b.parentNode; sw.querySelectorAll('button').forEach(function(x){ x.classList.toggle('on', x === b); }); show(sw.getAttribute('data-sw'), b.getAttribute('data-k')); return; }
  var th = e.target.closest('table.fsoh-sort th[data-s]');
  if (!th) return;
  var body = th.closest('table').tBodies[0], i = Array.prototype.indexOf.call(th.parentNode.children, th), num = th.getAttribute('data-s') === 'n', desc = !th.classList.contains('s-d');
  th.parentNode.querySelectorAll('th').forEach(function(x){ x.classList.remove('s-d', 's-a'); }); th.classList.add(desc ? 's-d' : 's-a');
  Array.prototype.slice.call(body.rows).sort(function(a, b){
    var x = a.cells[i].textContent.trim(), y = b.cells[i].textContent.trim();
    if (num) { x = parseFloat(x); y = parseFloat(y); if (isNaN(x)) x = -1e9; if (isNaN(y)) y = -1e9; return desc ? y - x : x - y; }
    return desc ? y.localeCompare(x) : x.localeCompare(y);
  }).forEach(function(r){ body.appendChild(r); });
});
document.addEventListener('change', function(e){ var s = e.target.closest('select[data-sel]'); if (s) show(s.getAttribute('data-sel'), s.value); });
})();
JS;
}
