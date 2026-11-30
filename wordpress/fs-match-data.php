<?php
/**
 * FS Match Data v1 (30 Nov 2026)
 *
 * The deep match data for match pages. Simon, 30 Nov 2026: "lets build the
 * matches. then clubs then players … take all labels off … very chart heavy."
 *
 * Wraps the output of FS Match Page v3.3 (that snippet is not edited) and adds
 * to every match page with the data; switch this off and the page is exactly
 * v3.3 again:
 *   Overview  xG race and momentum, under the key numbers
 *   Stats     every team stat in groups, with All / 1st half / 2nd half
 *   Shots     new tab: shot map, goal-mouth view, shots by situation and body part
 *   Players   new tab: sortable stats for every player, in four views
 *             (Attack, Passing, Defending, Goalkeeping)
 *   Line-ups  average positions for both sides (where passing data exists)
 * It also takes the "Data: ..." source line off every match page.
 *
 * Needs FS Charts v1 (the shared chart library). Thai League 1 games and any
 * other game whose match post carries a fotmob_match_id with full coverage;
 * games without the data show the page as before. Nothing is written to the
 * site. No source labels anywhere.
 *
 * Cache: the match feed is shared with snippet 208 (fs_mx_fm_get) when that
 * is on; otherwise this keeps its own copy (60 seconds while live, 6 hours
 * once finished). Passing data is cached the same way.
 */

if (!defined('ABSPATH')) return;
if (!defined('FS_MD_VER')) define('FS_MD_VER', '1.0.0');

/* ------------------------------------------------------------------ */
/* Fetch                                                               */
/* ------------------------------------------------------------------ */

function fs_md_fetch($url, $ttl) {
    $k = 'fs_md_' . md5($url);
    $c = get_transient($k);
    if (is_array($c)) return $c;
    $r = wp_remote_get($url, ['timeout' => 12, 'headers' => ['User-Agent' => 'Mozilla/5.0', 'Accept' => 'application/json']]);
    $j = null;
    if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) $j = json_decode(wp_remote_retrieve_body($r), true);
    if (is_array($j)) {
        set_transient($k, $j, $ttl);
        set_transient($k . '_s', $j, 7 * DAY_IN_SECONDS);   // stale copy for when the feed is down
        return $j;
    }
    $s = get_transient($k . '_s');
    return is_array($s) ? $s : null;
}

function fs_md_feed($fm) {
    $u = 'https://www.fotmob.com/api/data/matchDetails?matchId=' . rawurlencode($fm);
    if (function_exists('fs_mx_fm_get')) { $j = fs_mx_fm_get($u, 60); if (is_array($j)) return $j; }
    $j = fs_md_fetch($u, 60);
    // Finished games: keep for six hours.
    if (is_array($j) && !empty($j['header']['status']['finished'])) set_transient('fs_md_' . md5($u), $j, 6 * HOUR_IN_SECONDS);
    return $j;
}

/* ------------------------------------------------------------------ */
/* Model                                                               */
/* ------------------------------------------------------------------ */

function fs_md_num($v) {
    if ($v === null || $v === '' || is_bool($v)) return null;
    if (is_numeric($v)) return $v + 0;
    if (preg_match('/^\s*(-?\d+(?:\.\d+)?)/', (string) $v, $m)) return $m[1] + 0;
    return null;
}

/** Shot situation and body part, in house words. */
function fs_md_sit($s) {
    $m = ['RegularPlay' => 'Open play', 'FastBreak' => 'Counter-attack', 'FromCorner' => 'Corner', 'SetPiece' => 'Set piece', 'FreeKick' => 'Free kick', 'Penalty' => 'Penalty', 'ThrowInSetPiece' => 'Throw-in'];
    return $m[$s] ?? ($s ? preg_replace('/(?<!^)([A-Z])/', ' $1', $s) : 'Other');
}
function fs_md_body($s) { return ['LeftFoot' => 'Left foot', 'RightFoot' => 'Right foot', 'Header' => 'Header'][$s] ?? 'Other'; }
function fs_md_outcome($e) { return ['Goal' => 'Goal', 'AttemptSaved' => 'Saved', 'Miss' => 'Missed', 'Post' => 'Woodwork'][$e] ?? $e; }

/** Player stat label -> house column key. */
function fs_md_pcols() {
    return [
        'minutes_played' => ['Min', 'Minutes played'], 'rating_title' => ['Rating', 'Match rating'],
        'goals' => ['G', 'Goals'], 'assists' => ['A', 'Assists'], 'expected_goals' => ['xG', 'Expected goals'],
        'expected_assists' => ['xA', 'Expected assists'], 'total_shots' => ['Sh', 'Shots'], 'ShotsOnTarget' => ['SoT', 'Shots on target'],
        'chances_created' => ['KP', 'Chances created'], 'big_chance_created' => ['BCC', 'Big chances created'],
        'touches' => ['Tch', 'Touches'], 'touches_opp_box' => ['Box', 'Touches in the opposition box'],
        'dribbles_succeeded' => ['Drb', 'Successful dribbles'], 'accurate_passes' => ['Pass', 'Accurate passes'],
        'passes_into_final_third' => ['F3', 'Passes into the final third'], 'long_balls_accurate' => ['LB', 'Accurate long balls'],
        'accurate_crosses' => ['Crs', 'Accurate crosses'], 'dispossessed' => ['Disp', 'Dispossessed'],
        'matchstats.headers.tackles' => ['Tkl', 'Tackles'], 'interceptions' => ['Int', 'Interceptions'], 'recoveries' => ['Rec', 'Recoveries'],
        'clearances' => ['Clr', 'Clearances'], 'shot_blocks' => ['Blk', 'Blocks'], 'duel_won' => ['DW', 'Duels won'],
        'ground_duels_won' => ['GD', 'Ground duels won'], 'aerials_won' => ['Aer', 'Aerial duels won'], 'dribbled_past' => ['DP', 'Dribbled past'],
        'fouls' => ['Fls', 'Fouls committed'], 'was_fouled' => ['Fd', 'Was fouled'],
        'saves' => ['Sv', 'Saves'], 'goals_conceded' => ['GA', 'Goals conceded'], 'expected_goals_on_target_faced' => ['xGOTA', 'xGOT faced'],
        'goals_prevented' => ['GP', 'Goals prevented'], 'saves_inside_box' => ['SvB', 'Saves inside the box'],
        'keeper_high_claim' => ['HC', 'High claims'], 'keeper_diving_save' => ['Div', 'Diving saves'], 'keeper_sweeper' => ['Swp', 'Acted as sweeper'],
    ];
}

/** Title fallbacks for stats FotMob gives without a stable key. */
function fs_md_title_key($t) {
    static $m = null;
    if ($m === null) $m = ['FotMob rating' => 'rating_title', 'Expected goals (xG)' => 'expected_goals', 'Expected assists (xA)' => 'expected_assists',
        'Total shots' => 'total_shots', 'Shots on target' => 'ShotsOnTarget', 'Chances created' => 'chances_created', 'Big chances created' => 'big_chance_created',
        'Touches' => 'touches', 'Touches in opposition box' => 'touches_opp_box', 'Successful dribbles' => 'dribbles_succeeded', 'Accurate passes' => 'accurate_passes',
        'Passes into final third' => 'passes_into_final_third', 'Accurate long balls' => 'long_balls_accurate', 'Accurate crosses' => 'accurate_crosses',
        'Dispossessed' => 'dispossessed', 'Tackles' => 'matchstats.headers.tackles', 'Interceptions' => 'interceptions', 'Recoveries' => 'recoveries',
        'Clearances' => 'clearances', 'Blocks' => 'shot_blocks', 'Duels won' => 'duel_won', 'Ground duels won' => 'ground_duels_won',
        'Aerial duels won' => 'aerials_won', 'Dribbled past' => 'dribbled_past', 'Fouls committed' => 'fouls', 'Was fouled' => 'was_fouled',
        'Saves' => 'saves', 'Goals conceded' => 'goals_conceded', 'xGOT faced' => 'expected_goals_on_target_faced', 'Goals prevented' => 'goals_prevented',
        'Saves inside box' => 'saves_inside_box', 'High claim' => 'keeper_high_claim', 'Diving save' => 'keeper_diving_save', 'Acted as sweeper' => 'keeper_sweeper',
        'Minutes played' => 'minutes_played', 'Goals' => 'goals', 'Assists' => 'assists'];
    return $m[$t] ?? null;
}

/** Everything the panels need, from the match feed. Null when the game has no deep data. */
function fs_md_model($pid) {
    static $cache = [];
    $pid = (int) $pid;
    if (array_key_exists($pid, $cache)) return $cache[$pid];
    $cache[$pid] = null;
    $fm = (string) get_post_meta($pid, 'fotmob_match_id', true);
    if ($fm === '') return null;
    $j = fs_md_feed($fm);
    if (!$j || empty($j['header']['teams'])) return null;
    $c = $j['content'] ?? [];
    $st = $j['header']['status'] ?? [];
    if (empty($st['started'])) return null;
    $tid = [(string) ($j['header']['teams'][0]['id'] ?? ''), (string) ($j['header']['teams'][1]['id'] ?? '')];
    $sideOf = function ($t) use ($tid) { return (string) $t === $tid[1] ? 1 : 0; };

    /* shots */
    $shots = [];
    foreach ((array) ($c['shotmap']['shots'] ?? []) as $s) {
        $side = $sideOf($s['teamId'] ?? '');
        $og = !empty($s['isOwnGoal']);
        $shots[] = [
            'side' => $side, 'player' => (string) ($s['playerName'] ?? ''), 'pid' => (string) ($s['playerId'] ?? ''),
            'min' => (int) ($s['min'] ?? 0), 'added' => (int) ($s['minAdded'] ?? 0),
            'x' => (float) ($s['x'] ?? 0), 'y' => (float) ($s['y'] ?? 0), 'xg' => (float) ($s['expectedGoals'] ?? 0),
            'xgot' => isset($s['expectedGoalsOnTarget']) ? (float) $s['expectedGoalsOnTarget'] : null,
            'goal' => ($s['eventType'] ?? '') === 'Goal' && !$og, 'og' => $og, 'on' => !empty($s['isOnTarget']),
            'out' => fs_md_outcome($s['eventType'] ?? ''), 'sit' => fs_md_sit($s['situation'] ?? ''), 'body' => fs_md_body($s['shotType'] ?? ''),
            'box' => !empty($s['isFromInsideBox']),
            'gx' => isset($s['onGoalShot']['x']) ? (float) $s['onGoalShot']['x'] : null,
            'gy' => isset($s['onGoalShot']['y']) ? (float) $s['onGoalShot']['y'] : null,
        ];
    }
    foreach ($shots as &$s) $s['label'] = $s['out'] . ' · ' . $s['sit'];
    unset($s);
    $shots = array_values(array_filter($shots, function ($s) { return !$s['og']; }));

    /* team stats by period */
    $periods = [];
    foreach (['All' => 'Match', 'FirstHalf' => '1st half', 'SecondHalf' => '2nd half'] as $pk => $plab) {
        $groups = [];
        foreach ((array) ($c['stats']['Periods'][$pk]['stats'] ?? []) as $g) {
            $rows = [];
            foreach ((array) ($g['stats'] ?? []) as $s) {
                if (($s['type'] ?? '') === 'title') continue;
                $v = (array) ($s['stats'] ?? []);
                if (!array_key_exists(0, $v) || !array_key_exists(1, $v) || ($v[0] === null && $v[1] === null)) continue;
                $rows[] = ['label' => (string) ($s['title'] ?? ''), 'key' => (string) ($s['key'] ?? ''), 'h' => (string) $v[0], 'a' => (string) $v[1]];
            }
            if ($rows) $groups[] = ['title' => (string) ($g['title'] ?? ''), 'key' => (string) ($g['key'] ?? ''), 'rows' => $rows];
        }
        if ($groups) $periods[$pk] = ['label' => $plab, 'groups' => $groups];
    }

    /* players */
    $players = [];
    $cols = fs_md_pcols();
    foreach ((array) ($c['playerStats'] ?? []) as $id => $p) {
        if (empty($p['stats'])) continue;
        $row = ['id' => (string) ($p['id'] ?? $id), 'name' => (string) ($p['name'] ?? ''), 'side' => $sideOf($p['teamId'] ?? ''),
            'gk' => !empty($p['isGoalkeeper']), 'no' => (string) ($p['shirtNumber'] ?? ''), 'v' => [], 't' => []];
        foreach ((array) $p['stats'] as $g) {
            foreach ((array) ($g['stats'] ?? []) as $title => $s) {
                $k = (string) ($s['key'] ?? '');
                if (!isset($cols[$k])) $k = fs_md_title_key($title) ?? '';
                if ($k === '' || isset($row['v'][$k])) continue;
                $v = fs_md_num($s['stat']['value'] ?? null);
                if ($v === null) continue;
                $row['v'][$k] = $v;
                if (isset($s['stat']['total'])) $row['t'][$k] = fs_md_num($s['stat']['total']);
            }
        }
        $players[] = $row;
    }
    $lu = $c['lineup'] ?? [];
    $starters = [];
    foreach (['homeTeam', 'awayTeam'] as $side) foreach ((array) ($lu[$side]['starters'] ?? []) as $p) $starters[(string) ($p['id'] ?? '')] = true;
    foreach ($players as &$p) $p['xi'] = isset($starters[$p['id']]);
    unset($p);

    /* average positions */
    $avg = [[], []];
    if (!empty($c['hasPassNetwork'])) {
        $pn = fs_md_fetch('https://www.fotmob.com/api/data/passNetwork?matchId=' . rawurlencode($fm), !empty($st['finished']) ? 12 * HOUR_IN_SECONDS : 120);
        foreach (['home' => 0, 'away' => 1] as $k => $i) {
            foreach ((array) ($pn[$k]['players'] ?? []) as $p) {
                if (!isset($p['aggAvgX'])) continue;
                $avg[$i][] = ['name' => (string) ($p['name'] ?? ''), 'x' => (float) $p['aggAvgX'], 'y' => (float) $p['aggAvgY'],
                    'n' => (int) ($p['passesAttempted'] ?? 0), 'c' => (int) ($p['passesCompleted'] ?? 0), 'starter' => !empty($p['isStarter'])];
            }
        }
    }

    $mom = [];
    foreach ((array) ($c['momentum']['main']['data'] ?? []) as $p) if (isset($p['minute'])) $mom[] = [(float) $p['minute'], (float) ($p['value'] ?? 0)];

    $cache[$pid] = [
        'fm' => $fm, 'finished' => !empty($st['finished']),
        'shots' => $shots, 'periods' => $periods, 'players' => $players, 'avg' => $avg, 'momentum' => $mom,
        'zones' => [$c['attackingZones']['home']['total'] ?? null, $c['attackingZones']['away']['total'] ?? null],
    ];
    return $cache[$pid];
}

/* ------------------------------------------------------------------ */
/* Render                                                              */
/* ------------------------------------------------------------------ */

function fs_md_has($pid) { $d = fs_md_model($pid); return $d && ($d['shots'] || $d['periods'] || $d['players']); }

/** Goals as the charts want them: [side, minute, scorer]. Own goals credited to the side that benefited. */
function fs_md_goal_marks($d) {
    $g = [];
    foreach ($d['shots'] as $s) if ($s['goal']) $g[] = [$s['side'], $s['min'], $s['player']];
    return $g;
}

/** Overview additions: xG race and momentum. */
function fs_md_overview_html($pid, $H, $A) {
    $d = fs_md_model($pid);
    if (!$d) return '';
    $leg = fs_ch_legend([[$H['name'], '#0A3B25'], [$A['name'], '#b98f1c']]);
    $o = '';
    if ($d['shots']) {
        $o .= '<div class="fsch-card"><h4>xG race <small>chance quality as the game went on, goals marked</small></h4>' . fs_ch_xg_race($d['shots']) . $leg . '</div>';
    }
    if ($d['momentum']) {
        $o .= '<div class="fsch-card"><h4>Momentum <small>who was on top, minute by minute</small></h4>' . fs_ch_momentum($d['momentum'], fs_md_goal_marks($d))
            . fs_ch_legend([[$H['name'], '#0A3B25'], [$A['name'], '#e3c567']]) . '</div>';
    }
    if ($d['zones'][0] || $d['zones'][1]) {
        $o .= '<div class="fsch-card"><h4>Where they attacked</h4>' . fs_ch_zones($d['zones'][0], $d['zones'][1], [$H['name'], $A['name']]) . '</div>';
    }
    return $o;
}

/** A two-sided stat bar from FotMob's string values ("430 (87%)"). */
function fs_md_bar($label, $h, $a, $lowerBetter = false) {
    $hv = (float) (fs_md_num($h) ?? 0); $av = (float) (fs_md_num($a) ?? 0); $t = $hv + $av;
    $pct = $t > 0 ? $hv / $t * 100 : 50;
    $better = $hv === $av ? '' : ((($hv > $av) xor $lowerBetter) ? ' hl' : ' al');
    return '<div class="bar' . $better . '"><span class="v h">' . esc_html($h) . '</span><span class="l">' . esc_html($label) . '</span><span class="v a">' . esc_html($a) . '</span>'
        . '<span class="track"><i class="x" style="width:' . number_format($pct, 1, '.', '') . '%"></i><i class="y" style="width:' . number_format(100 - $pct, 1, '.', '') . '%"></i></span></div>';
}

/** Full team stats with a period switch. Uses the page's own bar style (.bar). */
function fs_md_stats_html($pid) {
    $d = fs_md_model($pid);
    if (!$d || !$d['periods']) return '';
    $lower = ['yellow_cards', 'red_cards', 'fouls', 'Offsides', 'big_chance_missed_title', 'ShotsOffTarget'];
    $names = ['top_stats' => 'Top stats', 'shots' => 'Shots', 'expected_goals' => 'Expected goals', 'passes' => 'Passing', 'defense' => 'Defending', 'duels' => 'Duels', 'discipline' => 'Discipline'];
    $o = '<div class="fsmd-per" role="tablist">';
    $first = true;
    foreach ($d['periods'] as $pk => $p) { $o .= '<button type="button" data-per="' . esc_attr($pk) . '"' . ($first ? ' class="on"' : '') . '>' . esc_html($p['label']) . '</button>'; $first = false; }
    $o .= '</div>';
    $first = true;
    foreach ($d['periods'] as $pk => $p) {
        $o .= '<div class="fsmd-pp' . ($first ? ' on' : '') . '" data-pp="' . esc_attr($pk) . '">';
        foreach ($p['groups'] as $g) {
            if ($g['key'] === 'top_stats') continue;   // the same rows sit in the groups below
            $o .= '<h3 class="sh">' . esc_html($names[$g['key']] ?? $g['title']) . '</h3>';
            foreach ($g['rows'] as $r) {
                $lab = $r['label'] === 'Big chances missed' ? 'Big chances missed' : $r['label'];
                $o .= fs_md_bar($lab, $r['h'], $r['a'], in_array($r['key'], $lower, true));
            }
        }
        $o .= '</div>';
        $first = false;
    }
    return $o;
}

/** Shots tab. */
function fs_md_shots_html($pid, $H, $A) {
    $d = fs_md_model($pid);
    if (!$d || !$d['shots']) return '';
    $S = $d['shots'];
    $sum = function ($side, $f) use ($S) { $n = 0; foreach ($S as $s) if ($s['side'] === $side) $n += $f($s); return $n; };
    $cnt = function ($side, $test) use ($S) { $n = 0; foreach ($S as $s) if ($s['side'] === $side && $test($s)) $n++; return $n; };

    $o = '<div class="fsch-card"><h4>Shot map <small>bigger circle, better chance · shaded = on target · black ring = goal</small></h4>'
        . '<div class="fsmd-pitchlab"><span>← ' . esc_html($H['name']) . '</span><span>' . esc_html($A['name']) . ' →</span></div>'
        . fs_ch_shotmap_match($S)
        . fs_ch_legend([[$H['name'], '#0A3B25'], [$A['name'], '#b98f1c'], ['Goal', '#111111', true]]) . '</div>';

    // headline shot numbers
    $rows = [
        ['Shots', $cnt(0, '__return_true'), $cnt(1, '__return_true')],
        ['On target', $cnt(0, function ($s) { return $s['on'] || $s['goal']; }), $cnt(1, function ($s) { return $s['on'] || $s['goal']; })],
        ['Inside the box', $cnt(0, function ($s) { return $s['box']; }), $cnt(1, function ($s) { return $s['box']; })],
        ['xG from shots', number_format($sum(0, function ($s) { return $s['xg']; }), 2), number_format($sum(1, function ($s) { return $s['xg']; }), 2)],
        ['xG per shot', number_format($cnt(0, '__return_true') ? $sum(0, function ($s) { return $s['xg']; }) / $cnt(0, '__return_true') : 0, 2),
                        number_format($cnt(1, '__return_true') ? $sum(1, function ($s) { return $s['xg']; }) / $cnt(1, '__return_true') : 0, 2)],
        ['Big chances (0.3 xG+)', $cnt(0, function ($s) { return $s['xg'] >= 0.3; }), $cnt(1, function ($s) { return $s['xg'] >= 0.3; })],
    ];
    $o .= '<div class="fsch-card"><h4>Shooting</h4>';
    foreach ($rows as $r) $o .= fs_md_bar($r[0], (string) $r[1], (string) $r[2]);
    $o .= '</div>';

    // goal mouth
    $onT = array_values(array_filter($S, function ($s) { return ($s['on'] || $s['goal']) && $s['gx'] !== null; }));
    if ($onT) $o .= '<div class="fsch-card"><h4>On target <small>where the shots were heading · bigger circle, harder to save</small></h4>' . fs_ch_goalmouth($onT)
        . fs_ch_legend([[$H['name'], '#0A3B25'], [$A['name'], '#b98f1c'], ['Goal', '#111111', true]]) . '</div>';

    // by situation and body part: xG split
    foreach (['sit' => 'How the chances came', 'body' => 'What they shot with'] as $k => $title) {
        $cats = [];
        foreach ($S as $s) { $c = $s[$k]; if (!isset($cats[$c])) $cats[$c] = [[0, 0, 0], [0, 0, 0]]; $cats[$c][$s['side']][0]++; $cats[$c][$s['side']][1] += $s['xg']; if ($s['goal']) $cats[$c][$s['side']][2]++; }
        uasort($cats, function ($a, $b) { return ($b[0][1] + $b[1][1]) <=> ($a[0][1] + $a[1][1]); });
        $o .= '<div class="fsch-card"><h4>' . esc_html($title) . ' <small>shots · xG · goals</small></h4><table class="fsmd-t sm"><thead><tr><th class="c"></th><th colspan="3">' . esc_html($H['name']) . '</th><th colspan="3">' . esc_html($A['name']) . '</th></tr>'
            . '<tr><th class="c"></th><th>Sh</th><th>xG</th><th>G</th><th>Sh</th><th>xG</th><th>G</th></tr></thead><tbody>';
        foreach ($cats as $c => $v) {
            $o .= '<tr><td class="c">' . esc_html($c) . '</td>';
            foreach ([0, 1] as $i) $o .= '<td>' . (int) $v[$i][0] . '</td><td>' . number_format($v[$i][1], 2) . '</td><td>' . (int) $v[$i][2] . '</td>';
            $o .= '</tr>';
        }
        $o .= '</tbody></table></div>';
    }

    // every shot, in order
    $list = $S;
    usort($list, function ($a, $b) { return $a['min'] <=> $b['min'] ?: $a['added'] <=> $b['added']; });
    $o .= '<div class="fsch-card"><h4>Every shot</h4><div class="fsmd-scroll"><table class="fsmd-t sm fsmd-sort"><thead><tr><th data-s="n">Min</th><th class="c" data-s="t">Player</th><th data-s="t">Team</th><th data-s="n">xG</th><th data-s="n">xGOT</th><th class="c" data-s="t">Result</th><th class="c hm" data-s="t">How</th></tr></thead><tbody>';
    foreach ($list as $s) {
        $o .= '<tr class="' . ($s['goal'] ? 'goal' : '') . '"><td data-v="' . ($s['min'] + $s['added'] / 100) . '">' . (int) $s['min'] . ($s['added'] ? '+' . (int) $s['added'] : '') . "'</td>"
            . '<td class="c">' . esc_html($s['player']) . '</td><td><i class="dot ' . ($s['side'] ? 'a' : 'h') . '"></i></td>'
            . '<td>' . number_format($s['xg'], 2) . '</td><td>' . ($s['xgot'] !== null && ($s['on'] || $s['goal']) ? number_format($s['xgot'], 2) : '–') . '</td>'
            . '<td class="c">' . esc_html($s['out']) . '</td><td class="c hm">' . esc_html($s['sit'] . ', ' . strtolower($s['body'])) . '</td></tr>';
    }
    $o .= '</tbody></table></div></div>';
    return $o;
}

/** Players tab: one sortable table, four views. $links: FotMob id -> URL. */
function fs_md_players_html($pid, $H, $A, $links = []) {
    $d = fs_md_model($pid);
    if (!$d || !$d['players']) return '';
    $cols = fs_md_pcols();
    $views = [
        'att' => ['Attack', ['minutes_played', 'rating_title', 'goals', 'assists', 'expected_goals', 'expected_assists', 'total_shots', 'ShotsOnTarget', 'chances_created', 'big_chance_created', 'touches_opp_box', 'dribbles_succeeded']],
        'pas' => ['Passing', ['minutes_played', 'rating_title', 'touches', 'accurate_passes', 'passes_into_final_third', 'long_balls_accurate', 'accurate_crosses', 'chances_created', 'expected_assists', 'dispossessed']],
        'def' => ['Defending', ['minutes_played', 'rating_title', 'matchstats.headers.tackles', 'interceptions', 'recoveries', 'clearances', 'shot_blocks', 'duel_won', 'ground_duels_won', 'aerials_won', 'dribbled_past', 'fouls']],
        'gk'  => ['Goalkeeping', ['minutes_played', 'rating_title', 'saves', 'goals_conceded', 'expected_goals_on_target_faced', 'goals_prevented', 'saves_inside_box', 'keeper_diving_save', 'keeper_high_claim', 'keeper_sweeper', 'accurate_passes', 'long_balls_accurate']],
    ];
    $o = '<div class="fsmd-per fsmd-views" role="tablist">';
    $f = true;
    foreach ($views as $k => $v) { $o .= '<button type="button" data-view="' . $k . '"' . ($f ? ' class="on"' : '') . '>' . esc_html($v[0]) . '</button>'; $f = false; }
    $o .= '</div><div class="fsmd-side"><button type="button" data-side="all" class="on">Both</button><button type="button" data-side="0">' . esc_html($H['name']) . '</button><button type="button" data-side="1">' . esc_html($A['name']) . '</button></div>';
    $f = true;
    foreach ($views as $k => $v) {
        $rows = array_values(array_filter($d['players'], function ($p) use ($k) { return $k === 'gk' ? $p['gk'] : !$p['gk']; }));
        usort($rows, function ($a, $b) { return ($b['v']['rating_title'] ?? 0) <=> ($a['v']['rating_title'] ?? 0); });
        $o .= '<div class="fsmd-vw' . ($f ? ' on' : '') . '" data-vw="' . $k . '"><div class="fsmd-scroll"><table class="fsmd-t fsmd-sort"><thead><tr><th class="c pn" data-s="t">Player</th>';
        foreach ($v[1] as $c) $o .= '<th data-s="n" title="' . esc_attr($cols[$c][1]) . '">' . esc_html($cols[$c][0]) . '</th>';
        $o .= '</tr></thead><tbody>';
        foreach ($rows as $p) {
            $nm = esc_html($p['name']);
            if (!empty($links[$p['id']])) $nm = '<a href="' . esc_url($links[$p['id']]) . '">' . $nm . '</a>';
            $o .= '<tr data-side="' . (int) $p['side'] . '"><td class="c pn"><i class="dot ' . ($p['side'] ? 'a' : 'h') . '"></i>' . $nm . (!$p['xi'] ? ' <small>sub</small>' : '') . '</td>';
            foreach ($v[1] as $c) {
                $val = $p['v'][$c] ?? null;
                if ($val === null) { $o .= '<td data-v="-1">–</td>'; continue; }
                $tot = $p['t'][$c] ?? null;
                $txt = $c === 'rating_title' ? number_format($val, 1) : (in_array($c, ['expected_goals', 'expected_assists', 'expected_goals_on_target_faced', 'goals_prevented'], true) ? number_format($val, 2) : (string) $val);
                if ($tot) $txt .= '<small>/' . (int) $tot . '</small>';
                $cls = $c === 'rating_title' ? ' class="rtg ' . ($val >= 7.5 ? 'hi' : ($val < 6 ? 'lo' : '')) . '"' : '';
                $o .= '<td data-v="' . esc_attr($val) . '"' . $cls . '>' . $txt . '</td>';
            }
            $o .= '</tr>';
        }
        $o .= '</tbody></table></div></div>';
        $f = false;
    }
    $o .= '<p class="fsmd-key">Tap a column to sort. ';
    $keys = [];
    foreach (['KP' => 'chances created', 'BCC' => 'big chances created', 'Box' => 'touches in the opposition box', 'F3' => 'passes into the final third', 'LB' => 'long balls', 'DW' => 'duels won', 'DP' => 'dribbled past', 'GP' => 'goals prevented', 'xGOTA' => 'xG on target faced'] as $a => $b) $keys[] = '<b>' . $a . '</b> ' . $b;
    $o .= implode(' · ', $keys) . '.</p>';
    return $o;
}

/** Line-ups addition: average positions, one pitch per side. */
function fs_md_avgpos_html($pid, $H, $A) {
    $d = fs_md_model($pid);
    if (!$d || (!$d['avg'][0] && !$d['avg'][1])) return '';
    return '<div class="fsch-card fsmd-avg"><h4>Average positions <small>starting XI · bigger circle, more passes · attacking up</small></h4><div class="fsch-grid2">'
        . '<div><div class="fsmd-cap">' . esc_html($H['name']) . '</div>' . fs_ch_avgpos($d['avg'][0], '#0A3B25') . '</div>'
        . '<div><div class="fsmd-cap a">' . esc_html($A['name']) . '</div>' . fs_ch_avgpos($d['avg'][1], '#b98f1c') . '</div></div></div>';
}

/** FotMob id -> site player URL, via the fotmob_id meta. No name matching. */
function fs_md_links($pid) {
    $d = fs_md_model($pid);
    if (!$d) return [];
    $ids = array_values(array_unique(array_map(function ($p) { return (string) $p['id']; }, $d['players'])));
    if (!$ids) return [];
    $posts = get_posts(['post_type' => 'player', 'post_status' => 'publish', 'posts_per_page' => 80, 'no_found_rows' => true,
        'meta_query' => [['key' => 'fotmob_id', 'value' => $ids, 'compare' => 'IN']]]);
    $out = [];
    foreach ($posts as $p) $out[(string) get_post_meta($p->ID, 'fotmob_id', true)] = get_permalink($p->ID);
    return $out;
}

/* ------------------------------------------------------------------ */
/* Assets                                                              */
/* ------------------------------------------------------------------ */

function fs_md_css() {
    return (function_exists('fs_ch_css') ? fs_ch_css() : '') . <<<'CSS'
.fsmp .fsmd-per,.fsmp .fsmd-side{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px}
.fsmp .fsmd-per button,.fsmp .fsmd-side button{font:900 11px Lato,sans-serif;letter-spacing:.6px;text-transform:uppercase;padding:7px 12px;border-radius:16px;border:1px solid #d6dcd8;background:#fff;color:#0A3B25;cursor:pointer}
.fsmp .fsmd-per button.on,.fsmp .fsmd-side button.on{background:#0A3B25;color:#fff;border-color:#0A3B25;box-shadow:inset 0 -2px 0 #e3c567}
.fsmp .fsmd-side button{text-transform:none;letter-spacing:0;font-size:12px}
.fsmp .fsmd-pp,.fsmp .fsmd-vw{display:none}.fsmp .fsmd-pp.on,.fsmp .fsmd-vw.on{display:block}
.fsmp .fsmd-pp>.sh:first-child{margin-top:4px}
.fsmp .fsmd-pitchlab{display:flex;justify-content:space-between;font:900 11px Lato,sans-serif;text-transform:uppercase;letter-spacing:.5px;margin:0 0 6px}
.fsmp .fsmd-pitchlab span:first-child{color:#0A3B25}.fsmp .fsmd-pitchlab span:last-child{color:#b98f1c}
.fsmp .fsmd-cap{font:900 12px Lato,sans-serif;text-transform:uppercase;letter-spacing:.6px;color:#0A3B25;text-align:center;margin-bottom:6px}
.fsmp .fsmd-cap.a{color:#b98f1c}
.fsmp .fsmd-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch;margin:0 -4px}
.fsmp table.fsmd-t{width:100%;border-collapse:collapse;font:13px Lato,sans-serif;margin:0;border:0}
.fsmp table.fsmd-t th{background:#0A3B25;color:#fff;font-size:10.5px;font-weight:900;letter-spacing:.5px;text-transform:uppercase;padding:8px 6px;text-align:center;border:0;white-space:nowrap}
.fsmp table.fsmd-t thead tr+tr th{background:#124d33}
.fsmp table.fsmd-t th[data-s]{cursor:pointer}
.fsmp table.fsmd-t th.s-d:after{content:' ▼';color:#e3c567;font-size:8px}.fsmp table.fsmd-t th.s-a:after{content:' ▲';color:#e3c567;font-size:8px}
.fsmp table.fsmd-t td{padding:7px 6px;text-align:center;border:0;border-bottom:1px solid #eee;white-space:nowrap}
.fsmp table.fsmd-t tbody tr:nth-child(even) td{background:#f9f9f9}
.fsmp table.fsmd-t .c{text-align:left}
.fsmp table.fsmd-t .pn{position:sticky;left:0;background:#fff;z-index:1;font-weight:700;min-width:150px}
.fsmp table.fsmd-t tbody tr:nth-child(even) .pn{background:#f9f9f9}
.fsmp table.fsmd-t th.pn{background:#0A3B25}
.fsmp table.fsmd-t td small{color:#888;font-size:10.5px}
.fsmp table.fsmd-t .pn small{font-weight:700;color:#999;margin-left:4px}
.fsmp table.fsmd-t td.rtg{font-weight:900;color:#0A3B25}.fsmp table.fsmd-t td.rtg.hi{color:#137a3d}.fsmp table.fsmd-t td.rtg.lo{color:#c1440e}
.fsmp table.fsmd-t tr.goal td{background:#fdf8ea!important;font-weight:700}
.fsmp table.fsmd-t.sm{font-size:12.5px}
.fsmp .dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:7px;vertical-align:0}
.fsmp .dot.h{background:#0A3B25}.fsmp .dot.a{background:#b98f1c}
.fsmp .fsmd-key{font-size:11.5px;color:#767676;line-height:1.6;margin:10px 0 0}
.fsmp .fsmd-key b{color:#333}
.fsmp .fsmd-avg{margin-top:16px}
@media (max-width:640px){.fsmp table.fsmd-t .hm{display:none}.fsmp table.fsmd-t .pn{min-width:120px}}
CSS;
}

function fs_md_js() {
    return <<<'JS'
(function(){
if (window.fsmdBound) return; window.fsmdBound = 1;
function sortTable(th){
  var tb = th.closest('table'), body = tb.tBodies[0], i = Array.prototype.indexOf.call(th.parentNode.children, th);
  var num = th.getAttribute('data-s') === 'n', desc = !th.classList.contains('s-d');
  th.parentNode.querySelectorAll('th').forEach(function(x){ x.classList.remove('s-d', 's-a'); });
  th.classList.add(desc ? 's-d' : 's-a');
  var rows = Array.prototype.slice.call(body.rows);
  rows.sort(function(a, b){
    var x = a.cells[i], y = b.cells[i];
    var vx = x.getAttribute('data-v') !== null ? x.getAttribute('data-v') : x.textContent.trim();
    var vy = y.getAttribute('data-v') !== null ? y.getAttribute('data-v') : y.textContent.trim();
    if (num) { vx = parseFloat(vx); vy = parseFloat(vy); if (isNaN(vx)) vx = -1e9; if (isNaN(vy)) vy = -1e9; return desc ? vy - vx : vx - vy; }
    return desc ? String(vy).localeCompare(vx) : String(vx).localeCompare(vy);
  });
  rows.forEach(function(r){ body.appendChild(r); });
}
document.addEventListener('click', function(e){
  var th = e.target.closest('.fsmp table.fsmd-sort th[data-s]');
  if (th) { sortTable(th); return; }
  var b = e.target.closest('.fsmp .fsmd-per button[data-per]');
  if (b) {
    var box = b.closest('.pane');
    box.querySelectorAll('.fsmd-per button[data-per]').forEach(function(x){ x.classList.toggle('on', x === b); });
    box.querySelectorAll('.fsmd-pp').forEach(function(p){ p.classList.toggle('on', p.getAttribute('data-pp') === b.getAttribute('data-per')); });
    return;
  }
  var v = e.target.closest('.fsmp .fsmd-views button[data-view]');
  if (v) {
    var pane = v.closest('.pane');
    pane.querySelectorAll('.fsmd-views button').forEach(function(x){ x.classList.toggle('on', x === v); });
    pane.querySelectorAll('.fsmd-vw').forEach(function(p){ p.classList.toggle('on', p.getAttribute('data-vw') === v.getAttribute('data-view')); });
    return;
  }
  var s = e.target.closest('.fsmp .fsmd-side button[data-side]');
  if (s) {
    var pn = s.closest('.pane'), want = s.getAttribute('data-side');
    pn.querySelectorAll('.fsmd-side button').forEach(function(x){ x.classList.toggle('on', x === s); });
    pn.querySelectorAll('.fsmd-vw tbody tr').forEach(function(r){ r.style.display = (want === 'all' || r.getAttribute('data-side') === want) ? '' : 'none'; });
  }
});
})();
JS;
}

/* ------------------------------------------------------------------ */
/* Hooking into FS Match Page v3.3 without editing it                  */
/* The page's HTML is wrapped: new tabs and panels added, the source   */
/* line removed. Same on the first load and on the live refresh.       */
/* Switch this snippet off and the match page is exactly v3.3 again.   */
/* ------------------------------------------------------------------ */

/** Add the deep data to the match page HTML, and take the source line off every match page. */
function fs_md_transform($html, $pid) {
    if (!is_string($html) || strpos($html, 'class="fsmp"') === false) return $html;
    // All labels off (Simon, 30 Nov 2026): no source line on any match page.
    $html = preg_replace('#<p class="method">.*?</p>#s', '', $html);
    if (!function_exists('fs_ch_css') || !function_exists('fs_mp3_model_cached') || !fs_md_has($pid)) return $html;
    $m = fs_mp3_model_cached($pid);
    if (!empty($m['pre'])) return $html;
    $H = $m['home']; $A = $m['away'];

    $ov = fs_md_overview_html($pid, $H, $A);
    $st = fs_md_stats_html($pid);
    $sh = fs_md_shots_html($pid, $H, $A);
    $pl = fs_md_players_html($pid, $H, $A, fs_md_links($pid));
    $av = fs_md_avgpos_html($pid, $H, $A);

    // Overview: charts above the timeline (or at the end of the overview).
    if ($ov !== '') {
        $tl = '<h3 class="sh">Match timeline</h3>';
        if (($p = strpos($html, $tl)) !== false) $html = substr_replace($html, $ov . $tl, $p, strlen($tl));
        else $html = preg_replace('#(<section class="pane on" data-pane="overview" role="tabpanel">.*?)(</section>)#s', '$1' . str_replace(['\\', '$'], ['\\\\', '\$'], $ov) . '$2', $html, 1);
    }

    // Stats: the full set replaces the short list; the possession ring stays on top.
    if ($st !== '') {
        $ring = '';
        if (preg_match('#<div class="poss">.*?</div></div></div>#s', $html, $mm)) $ring = $mm[0];
        $head = '<div class="st-head"><span>' . fs_mp3_crest($H, 'sm') . esc_html($H['name']) . '</span><span>' . esc_html($A['name']) . fs_mp3_crest($A, 'sm') . '</span></div>';
        $pane = '<section class="pane" data-pane="stats" role="tabpanel">' . $head . $ring . $st . '</section>';
        if (strpos($html, 'data-pane="stats"') !== false) {
            $html = preg_replace('#<section class="pane" data-pane="stats" role="tabpanel">.*?</section>#s', str_replace(['\\', '$'], ['\\\\', '\$'], $pane), $html, 1);
        } else {
            $html = fs_md_insert_pane($html, 'stats', 'Stats', $pane, 'after-overview');
        }
    }

    // New tabs: Shots and Players, before Line-ups.
    if ($sh !== '') $html = fs_md_insert_pane($html, 'shots', 'Shots', '<section class="pane" data-pane="shots" role="tabpanel">' . $sh . '</section>');
    if ($pl !== '') $html = fs_md_insert_pane($html, 'players', 'Players', '<section class="pane" data-pane="players" role="tabpanel">' . $pl . '</section>');

    // Line-ups: average positions under the lists.
    if ($av !== '' && strpos($html, 'data-pane="lineups"') !== false) {
        if (strpos($html, '<p class="key"><em class="rt hi">') !== false) $html = str_replace('<p class="key"><em class="rt hi">', $av . '<p class="key"><em class="rt hi">', $html);
        else $html = preg_replace('#(<section class="pane" data-pane="lineups" role="tabpanel">.*</div>)(</section>)#s', '$1' . str_replace(['\\', '$'], ['\\\\', '\$'], $av) . '$2', $html, 1);
    }
    return $html;
}

/** Add a tab button and its pane: before Line-ups when there is one, otherwise at the end. */
function fs_md_insert_pane($html, $key, $label, $pane, $where = 'before-lineups') {
    $btn = '<button type="button" role="tab" data-tab="' . $key . '" aria-selected="false">' . esc_html($label) . '</button>';
    if ($where === 'after-overview' && preg_match('#<button type="button" role="tab" data-tab="overview"[^>]*>[^<]*</button>#', $html)) {
        $html = preg_replace('#(<button type="button" role="tab" data-tab="overview"[^>]*>[^<]*</button>)#', '$1' . $btn, $html, 1);
        $html = preg_replace('#(<section class="pane on" data-pane="overview" role="tabpanel">.*?</section>)#s', '$1' . str_replace(['\\', '$'], ['\\\\', '\$'], $pane), $html, 1);
        return $html;
    }
    if (strpos($html, 'data-tab="lineups"') !== false) {
        $html = str_replace('<button type="button" role="tab" data-tab="lineups"', $btn . '<button type="button" role="tab" data-tab="lineups"', $html);
        $html = str_replace('<section class="pane" data-pane="lineups"', $pane . '<section class="pane" data-pane="lineups"', $html);
    } else {
        $html = preg_replace('#</nav>#', $btn . '</nav>', $html, 1);
        $html = preg_replace('#</div>(<script type="application/json" class="fsmp-card">)#', str_replace(['\\', '$'], ['\\\\', '\$'], $pane) . '</div>$1', $html, 1);
    }
    return $html;
}

/** Wrap the match page shortcode (v3.3 registers it at init 99). */
add_action('init', function () {
    if (!function_exists('fs_mp3_shortcode')) return;
    $wrap = function ($atts = []) {
        $a = shortcode_atts(['id' => 0], (array) $atts);
        $pid = (int) $a['id'] ?: (int) get_the_ID();
        return fs_md_transform(fs_mp3_shortcode($atts), $pid);
    };
    remove_shortcode('fs_match_report_graphic');
    add_shortcode('fs_match_report_graphic', $wrap);
    remove_shortcode('fs_match_page');
    add_shortcode('fs_match_page', $wrap);
}, 100);

/** The live refresh (fs/v1/match-page) gets the same treatment. */
add_filter('rest_post_dispatch', function ($res, $server, $req) {
    if (!($res instanceof WP_REST_Response) || $req->get_route() !== '/fs/v1/match-page') return $res;
    $d = $res->get_data();
    if (is_array($d) && isset($d['html'])) { $d['html'] = fs_md_transform($d['html'], (int) $req['id']); $res->set_data($d); }
    return $res;
}, 10, 3);

add_action('wp_head', function () {
    if (!is_singular('matches')) return;
    echo '<style id="fsmd-css">' . fs_md_css() . '</style>';
}, 31);

add_action('wp_footer', function () {
    if (!is_singular('matches')) return;
    echo '<script id="fsmd-js">' . fs_md_js() . '</script>';
}, 41);
