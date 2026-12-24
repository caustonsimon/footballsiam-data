/**
 * FS Forecast v1 (24 Dec 2026)
 *
 * One forecast for Thai League 1. src/forecast.py (footballsiam-data) sends the
 * open fixtures here; match pages, share cards and the Friday preview read them.
 * Works alongside "FS MatchPage" (snippet 227) without editing it. Switch this
 * off and match pages go back to their own estimate.
 *
 * POST fs/v1/forecast  (administrators) store the open forecasts and scorecard
 * GET  fs/v1/forecast  (public) open forecasts; editors also get the scorecard
 */
if (!defined('ABSPATH')) return;

function fs_fc_get() {
    $d = get_option('fs_forecast', []);
    return is_array($d) ? $d : [];
}

/** The match page's "model" block, from the stored forecast. */
function fs_fc_model($f) {
    return ['h' => (int) $f['pct'][0], 'd' => (int) $f['pct'][1], 'a' => (int) $f['pct'][2],
            'score' => str_replace('-', '–', (string) $f['score']), 'basis' => 'forecast',
            'lh' => (float) $f['xg'][0], 'la' => (float) $f['xg'][1]];
}

/* The match page keeps its preview in the transient fs_mp3_pre_<match id>. For a match
   with a forecast, hand back that preview with the forecast in place of the page's own. */
add_action('init', function () {
    $d = fs_fc_get();
    foreach ((array) ($d['fixtures'] ?? []) as $f) {
        $pid = (int) ($f['post'] ?? 0);
        if (!$pid) continue;
        add_filter('pre_transient_fs_mp3_pre_' . $pid, function ($pre) use ($pid, $f) {
            static $busy = [];
            if (!empty($busy[$pid]) || !function_exists('fs_mp3_model')) return $pre;
            $busy[$pid] = true;
            $c = get_transient('fs_mp3_pre_' . $pid);
            if (!is_array($c)) {
                $m = fs_mp3_model($pid);
                $c = $m['pre'] ?? null;
            }
            unset($busy[$pid]);
            if (!is_array($c)) return $pre;
            $c['model'] = fs_fc_model($f);
            return $c;
        });
    }
}, 20);

/** The line under the chart describes the page's own estimate; say what the forecast is instead. */
function fs_fc_note($html, $pid) {
    $has = false;
    foreach ((array) (fs_fc_get()['fixtures'] ?? []) as $f) if ((int) ($f['post'] ?? 0) === (int) $pid) $has = true;
    if (!$has || !is_string($html)) return $html;
    $note = 'Football Siam model: each side\'s goals and expected goals over the past three years, recent matches counting most, with home advantage. A guide, not a tip.';
    return preg_replace('#<p class="pnote">.*?</p>#s', '<p class="pnote">' . esc_html($note) . '</p>', $html, 1);
}
add_filter('do_shortcode_tag', function ($out, $tag, $attr) {
    if ($tag !== 'fs_match_report_graphic' && $tag !== 'fs_match_page') return $out;
    $pid = (int) (is_array($attr) ? ($attr['id'] ?? 0) : 0) ?: (int) get_the_ID();
    return fs_fc_note($out, $pid);
}, 10, 3);
add_filter('rest_request_after_callbacks', function ($res, $handler, $req) {
    if ($req->get_route() !== '/fs/v1/match-page' || !($res instanceof WP_REST_Response)) return $res;
    $d = $res->get_data();
    if (isset($d['html'])) { $d['html'] = fs_fc_note($d['html'], (int) $req['id']); $res->set_data($d); }
    return $res;
}, 10, 3);

add_action('rest_api_init', function () {
    register_rest_route('fs/v1', '/forecast', [
        [
            'methods' => 'GET', 'permission_callback' => '__return_true',
            'callback' => function () {
                $d = fs_fc_get();
                if (!current_user_can('edit_posts')) unset($d['scorecard']);
                return new WP_REST_Response($d, 200);
            },
        ],
        [
            'methods' => 'POST',
            'permission_callback' => function () { return current_user_can('manage_options'); },
            'callback' => function ($req) {
                $in = $req->get_json_params();
                if (!is_array($in) || !isset($in['fixtures']) || !is_array($in['fixtures']) || count($in['fixtures']) > 60)
                    return new WP_Error('fs_fc', 'Bad payload', ['status' => 400]);
                $fx = []; $missing = [];
                foreach ($in['fixtures'] as $fsid => $f) {
                    $pct = array_map('intval', (array) ($f['pct'] ?? []));
                    $xg = array_map('floatval', (array) ($f['xg'] ?? []));
                    if (!ctype_digit((string) $fsid) || count($pct) !== 3 || array_sum($pct) !== 100 || min($pct) < 0 || count($xg) !== 2)
                        return new WP_Error('fs_fc', 'Bad fixture ' . sanitize_text_field((string) $fsid), ['status' => 400]);
                    $ids = get_posts(['post_type' => 'matches', 'post_status' => 'publish', 'posts_per_page' => 2, 'fields' => 'ids',
                        'no_found_rows' => true, 'meta_key' => 'footystats_match_id', 'meta_value' => (string) $fsid]);
                    if (count($ids) !== 1) { $missing[] = (string) $fsid; continue; }
                    $score = (string) ($f['score'] ?? '');
                    $fx[(string) $fsid] = ['post' => (int) $ids[0], 'mw' => (int) ($f['mw'] ?? 0),
                        'home' => sanitize_text_field((string) ($f['home'] ?? '')), 'away' => sanitize_text_field((string) ($f['away'] ?? '')),
                        'ko' => (int) ($f['ko'] ?? 0), 'pct' => $pct, 'xg' => $xg, 'score' => preg_match('/^\d+-\d+$/', $score) ? $score : ''];
                }
                update_option('fs_forecast', ['generated' => sanitize_text_field((string) ($in['generated'] ?? '')),
                    'model' => sanitize_text_field((string) ($in['model'] ?? '')), 'fixtures' => $fx,
                    'scorecard' => is_array($in['scorecard'] ?? null) ? $in['scorecard'] : []], true);
                foreach ($fx as $f) { delete_transient('fs_mp3_pre_' . $f['post']); do_action('litespeed_purge_post', $f['post']); }
                return ['stored' => count($fx), 'missing' => $missing];
            },
        ],
    ]);
});
