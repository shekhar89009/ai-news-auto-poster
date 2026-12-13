<?php
/**
 * Plugin Name:       AI News Auto Poster
 * Plugin URI:        https://newsdailyhai.com/
 * Description:       RSS ya NewsData.io se news lekar free AI API (Gemini / Groq) se rewrite karta hai aur category-wise schedule ke hisab se SEO, tags aur featured image credit ke saath WordPress mein auto-post karta hai.
 * Version:           2.2.0
 * Requires at least: 5.3
 * Requires PHP:      7.2
 * Author:            News Daily Hai
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ai-news-auto-poster
 */
if (!defined('ABSPATH')) exit;

define('ANAP_VERSION', '2.2.0');
define('ANAP_FILE', __FILE__);
define('ANAP_DIR', plugin_dir_path(__FILE__));

// Self-hosted auto-update (sirf GitHub/own-server wale build mein hota hai; wordpress.org build mein ye file nahi hoti)
add_action('plugins_loaded', function () {
    if (file_exists(ANAP_DIR . 'includes/updater.php')) {
        require_once ANAP_DIR . 'includes/updater.php';
        new ANAP_Updater();
    }
});
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('edit.php?page=anap')) . '">Settings</a>');
    return $links;
});

class ANAP {
    const OPT   = 'anap_settings';
    const LOG   = 'anap_log';
    const SEEN  = 'anap_seen';
    const SLOTS = 'anap_slots';
    const HOOK  = 'anap_cron_event';
    const NDCATS = ['top', 'business', 'crime', 'domestic', 'education', 'entertainment', 'environment', 'food', 'health', 'lifestyle', 'other', 'politics', 'science', 'sports', 'technology', 'tourism', 'world'];

    public static function init() {
        add_filter('cron_schedules', [__CLASS__, 'schedules']);
        add_action('init', [__CLASS__, 'ensure_cron']);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_anap_save', [__CLASS__, 'save']);
        add_action('admin_post_anap_clearlog', [__CLASS__, 'clear_log']);
        add_action(self::HOOK, [__CLASS__, 'cron_run']);
        add_action('wp_head', [__CLASS__, 'head_meta'], 1);
        register_activation_hook(__FILE__, [__CLASS__, 'ensure_cron']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'deactivate']);
    }

    public static function schedules($s) {
        $s['anap_15min'] = ['interval' => 900, 'display' => 'Every 15 minutes (AI News Poster)'];
        return $s;
    }
    public static function ensure_cron() {
        $ev = function_exists('wp_get_scheduled_event') ? wp_get_scheduled_event(self::HOOK) : null;
        if (!$ev || $ev->schedule !== 'anap_15min') {
            wp_clear_scheduled_hook(self::HOOK);
            wp_schedule_event(time() + 60, 'anap_15min', self::HOOK);
        }
    }
    public static function deactivate() { wp_clear_scheduled_hook(self::HOOK); }

    public static function head_meta() {
        if (!is_singular('post')) return;
        if (defined('WPSEO_VERSION') || defined('RANK_MATH_VERSION') || defined('AIOSEO_VERSION') || defined('SEOPRESS_VERSION')) return;
        $d = get_post_meta(get_the_ID(), '_anap_meta_desc', true);
        if ($d) echo '<meta name="description" content="' . esc_attr($d) . '">' . "\n";
    }

    /* ---------- Settings ---------- */
    public static function defaults() {
        return [
            'enabled'      => 1,
            'provider'     => 'gemini',
            'gemini_keys'  => '',
            'groq_keys'    => '',
            'newsdata_keys'=> '',
            'gemini_model' => 'gemini-2.5-flash',
            'groq_model'   => 'llama-3.3-70b-versatile',
            'fallback'     => 1,
            'feeds'        => "https://feeds.bbci.co.uk/hindi/rss.xml",
            'language'     => 'Hindi',
            'per_day'      => 3,
            'status'       => 'publish',
            'use_images'   => 1,
            'cats'         => [],
        ];
    }

    public static function opts() {
        $saved = get_option(self::OPT, []);
        if (!is_array($saved)) $saved = [];
        if (!empty($saved['api_key']) && empty($saved['gemini_keys']) && empty($saved['groq_keys'])) {
            $k = (($saved['provider'] ?? 'gemini') === 'groq') ? 'groq_keys' : 'gemini_keys';
            $saved[$k] = $saved['api_key'];
        }
        $saved = wp_parse_args($saved, self::defaults());
        // purane format (days + times / auto plan) ko naye per-day format mein badlo
        foreach ((array)$saved['cats'] as $id => $c) {
            if (isset($c['sched'])) continue;
            $sc = [];
            if (($c['mode'] ?? 'manual') === 'auto' && !empty($c['plan'])) {
                foreach ($c['plan'] as $d => $ts) $sc[(int)$d] = ((array)$ts)[0] ?? '09:00';
            } else {
                $tt = self::parse_times($c['times'] ?? '');
                foreach ((array)($c['days'] ?? []) as $d) $sc[(int)$d] = $tt[0] ?? '09:00';
            }
            $saved['cats'][$id]['sched'] = $sc;
            $saved['cats'][$id]['weekly'] = 0;
        }
        return $saved;
    }

    public static function parse_keys($text) {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string)$text) as $k) {
            $k = preg_replace('/[^A-Za-z0-9_\-\.]/', '', trim($k));
            if (strlen($k) >= 15) $out[$k] = $k;
        }
        return array_values($out);
    }

    public static function parse_times($text) {
        $out = [];
        if (preg_match_all('/(\d{1,2})\s*[:.]\s*(\d{2})/', (string)$text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $h = (int)$x[1]; $i = (int)$x[2];
                if ($h <= 23 && $i <= 59) $out[sprintf('%02d:%02d', $h, $i)] = 1;
            }
        }
        $t = array_keys($out); sort($t);
        return array_slice($t, 0, 6);
    }

    public static function sanitize($in) {
        $o = [];
        $o['enabled']  = empty($in['enabled']) ? 0 : 1;
        $o['provider'] = in_array($in['provider'] ?? '', ['gemini', 'groq'], true) ? $in['provider'] : 'gemini';
        $o['newsdata_keys'] = implode("\n", self::parse_keys($in['newsdata_keys'] ?? ''));
        $o['gemini_keys'] = implode("\n", self::parse_keys($in['gemini_keys'] ?? ''));
        $o['groq_keys']   = implode("\n", self::parse_keys($in['groq_keys'] ?? ''));
        $o['gemini_model'] = sanitize_text_field($in['gemini_model'] ?? '') ?: 'gemini-2.5-flash';
        $o['groq_model']   = sanitize_text_field($in['groq_model'] ?? '') ?: 'llama-3.3-70b-versatile';
        $o['fallback']  = empty($in['fallback']) ? 0 : 1;
        $o['feeds']     = sanitize_textarea_field($in['feeds'] ?? '');
        $o['language']  = sanitize_text_field($in['language'] ?? 'Hindi');
        $o['per_day']   = max(1, min(30, (int)($in['per_day'] ?? 6)));
        $o['status']    = in_array($in['status'] ?? '', ['publish', 'draft', 'pending'], true) ? $in['status'] : 'publish';
        $o['use_images']= empty($in['use_images']) ? 0 : 1;
        $o['cats'] = [];
        foreach ((array)($in['cats'] ?? []) as $cid => $c) {
            $cid = (int)$cid;
            if (!$cid || !is_array($c)) continue;
            $sched = [];
            foreach ((array)($c['sched'] ?? []) as $d => $x) {
                $d = (int)$d;
                if ($d < 1 || $d > 7 || empty($x['on'])) continue;
                $h = max(1, min(12, (int)($x['h'] ?? 9)));
                $m = max(0, min(59, (int)($x['m'] ?? 0)));
                $pm = (($x['ap'] ?? 'AM') === 'PM');
                $sched[$d] = sprintf('%02d:%02d', ($h % 12) + ($pm ? 12 : 0), $m);
            }
            ksort($sched);
            $o['cats'][$cid] = [
                'on'     => empty($c['on']) ? 0 : 1,
                'feeds'  => sanitize_textarea_field($c['feeds'] ?? ''),
                'sched'  => $sched,
                'weekly' => max(0, min(7, (int)($c['weekly'] ?? 0))),
                'src'    => (($c['src'] ?? '') === 'newsdata') ? 'newsdata' : 'rss',
                'nd_cat'     => in_array($c['nd_cat'] ?? '', self::NDCATS, true) ? $c['nd_cat'] : 'top',
                'nd_country' => preg_replace('/[^a-z,]/', '', strtolower($c['nd_country'] ?? '')) ?: 'in',
                'nd_lang'    => preg_replace('/[^a-z,]/', '', strtolower($c['nd_lang'] ?? '')) ?: 'hi',
                'nd_q'       => sanitize_text_field($c['nd_q'] ?? ''),
            ];
        }
        return $o;
    }

    /* "HH:MM" (24h) -> "9:30 AM" */
    public static function fmt12($t) {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', (string)$t, $m)) return (string)$t;
        $h = (int)$m[1];
        return (($h % 12) ?: 12) . ':' . $m[2] . ' ' . ($h >= 12 ? 'PM' : 'AM');
    }

    /* Auto-plan: weekly > 0 wali categories ko hafte ke alag-alag dino mein baanto, har din alag-alag time do */
    public static function autoplan($o) {
        $cap  = max(1, (int)$o['per_day']);
        $cats = $o['cats'];
        $load = array_fill(1, 7, 0);
        $used = array_fill(1, 7, []);
        $auto = [];
        foreach ($cats as $id => $c) {
            if (empty($c['on'])) continue;
            if ((int)$c['weekly'] > 0) { $auto[] = $id; continue; }
            foreach ((array)$c['sched'] as $d => $t) { $load[$d]++; $used[$d][$t] = 1; }
        }
        usort($auto, function ($a, $b) use ($cats) { $x = $cats[$b]['weekly'] <=> $cats[$a]['weekly']; return $x ?: ($a <=> $b); });
        $pool = ['08:00', '10:30', '13:00', '16:30', '19:00', '21:30', '07:00', '09:15', '11:45', '14:30', '15:45', '18:00', '20:15', '22:30'];
        foreach ($auto as $pos => $id) {
            $n = min(7, (int)$cats[$id]['weekly']);
            $chosen = [];
            $off = $pos % 7;
            for ($i = 0; $i < $n; $i++) {
                $ideal = (int)floor($i * 7 / $n) + $off;
                $best = null; $bs = PHP_INT_MAX;
                for ($d = 1; $d <= 7; $d++) {
                    if (isset($chosen[$d])) continue;
                    $dist = abs((($d - 1) - $ideal) % 7); $dist = min($dist, 7 - $dist);
                    $score = $load[$d] * 10 + $dist + ($load[$d] >= $cap ? 1000 : 0);
                    if ($score < $bs) { $bs = $score; $best = $d; }
                }
                $chosen[$best] = 1; $load[$best]++;
            }
            ksort($chosen);
            $sched = []; $mine = [];
            foreach (array_keys($chosen) as $d) {
                $start = ($d + count($used[$d])) % count($pool);
                $t = null; $fallback = null;
                for ($j = 0; $j < count($pool); $j++) {
                    $try = $pool[($start + $j) % count($pool)];
                    if (isset($used[$d][$try])) continue;            // us din kisi aur category ka time
                    if (!isset($mine[$try])) { $t = $try; break; }   // is category ke doosre din se bhi alag
                    if ($fallback === null) $fallback = $try;
                }
                if ($t === null) $t = $fallback ?? $pool[$start];
                $used[$d][$t] = 1; $mine[$t] = 1;
                $sched[$d] = $t;
            }
            $cats[$id]['sched'] = $sched;
        }
        return $cats;
    }

    /* 7 categories x din mein 3 slot (9 AM, 3 PM, 7 PM): har category hafte mein 3 baar, har baar alag time, ek din mein ek hi baar */
    public static function preset7($o, $ids) {
        $cats  = $o['cats'];
        $slots = ['09:00', '15:00', '19:00'];
        $ids   = array_values($ids);
        foreach ($ids as $c => $id) {
            $sched = [];
            for ($sl = 0; $sl < 3; $sl++) {
                $d = (($c - 2 * $sl) % 7 + 7) % 7;      // 0 = Mon
                $sched[$d + 1] = $slots[$sl];
            }
            ksort($sched);
            $cats[$id]['sched']  = $sched;
            $cats[$id]['weekly'] = 0;
        }
        return $cats;
    }

    public static function week_matrix($o) {
        $m = array_fill(1, 7, []);
        foreach ($o['cats'] as $id => $c) {
            if (empty($c['on'])) continue;
            $cat = get_category($id);
            $nm = ($cat && !is_wp_error($cat)) ? $cat->name : ('#' . $id);
            foreach ((array)$c['sched'] as $d => $t) $m[$d][] = [$nm, $t];
        }
        foreach ($m as $d => $l) { usort($l, function ($a, $b) { return strcmp($a[1], $b[1]); }); $m[$d] = $l; }
        return $m;
    }

    public static function menu() {
        add_submenu_page('edit.php', 'AI News Auto Poster', 'AI News Poster', 'manage_options', 'anap', [__CLASS__, 'page'], 1);
    }

    public static function page() {
        if (!current_user_can('manage_options')) return;
        $o = self::opts(); $n = self::OPT;
        $log = get_option(self::LOG, []);
        $cats = get_categories(['hide_empty' => false, 'orderby' => 'name']);
        $dn = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $tabs = ['api' => '1. API Keys', 'content' => '2. Content & Posting', 'schedule' => '3. Category Schedule', 'log' => '4. Log'];
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'api';
        if (!isset($tabs[$tab])) $tab = 'api';
        $show = function ($t) use ($tab) { return $t === $tab ? '' : ' style="display:none"'; };
        ?>
<style>
.anap-wrap{max-width:1100px}
.anap-wrap *,.anap-wrap *::before,.anap-wrap *::after{box-sizing:border-box}
.anap-wrap input[type=text],.anap-wrap input[type=number],.anap-wrap select,.anap-wrap textarea{max-width:100%}
.anap-wrap textarea,.anap-wrap .code{word-break:break-all}
.anap-wrap p,.anap-wrap td,.anap-wrap th,.anap-wrap .description{overflow-wrap:anywhere}
.anap-wrap .large-text{width:100%}
#anap-tabs{display:flex;flex-wrap:wrap;gap:4px}
#anap-tabs .nav-tab{float:none;margin:0}
.anap-scroll{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
.anap-overview{width:100%;margin-bottom:8px}
.anap-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 14px;margin:12px 0 16px;display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.anap-box .anap-box-text{flex:1 1 260px}
.anap-tools{margin:0 0 10px;display:flex;gap:8px;flex-wrap:wrap}

/* category card */
.anap-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;margin:0 0 12px;overflow:hidden;box-shadow:0 1px 2px rgba(0,0,0,.04);width:100%}
.anap-card-head{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;padding:12px 16px;background:#f6f7f7}
.anap-card-head h3{margin:0;font-size:16px;flex:1 1 150px}
.anap-sum{flex:1 1 100%;order:9;margin:0;color:#50575e;font-size:12px}
.anap-badge{display:inline-block;padding:1px 8px;border-radius:10px;background:#e0e7ff;color:#1d2f8f;font-size:11px;font-weight:600;margin-left:6px}
.anap-body{padding:16px;border-top:1px solid #dcdcde}
.anap-card.is-closed .anap-body{display:none}
.anap-switch{display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600;position:relative}
.anap-switch input{position:absolute;opacity:0;width:1px;height:1px}
.anap-switch .trk{width:40px;height:22px;border-radius:11px;background:#a7aaad;position:relative;transition:background .15s}
.anap-switch .trk::after{content:"";position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:#fff;transition:left .15s}
.anap-switch input:checked + .trk{background:#00a32a}
.anap-switch input:checked + .trk::after{left:20px}
.anap-switch input:focus-visible + .trk{outline:2px solid #2271b1;outline-offset:2px}
.anap-sec{position:relative;margin:0 0 18px}
.anap-sec:last-child{margin-bottom:0}
.anap-sec h4{margin:0 0 4px;font-size:14px}
.anap-hint{margin:0 0 10px;color:#646970;font-size:12px}

/* day rows */
.anap-days{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:8px}
.anap-day{position:relative;display:flex;align-items:center;gap:8px;border:1px solid #dcdcde;border-radius:6px;padding:6px 8px;background:#fafafa}
.anap-chk,.anap-r{position:absolute;opacity:0;width:1px;height:1px}
.anap-daybtn{flex:0 0 52px;text-align:center;padding:6px 0;border-radius:5px;border:1px solid #c3c4c7;background:#fff;cursor:pointer;font-weight:600;user-select:none}
.anap-chk:checked + .anap-daybtn{background:#2271b1;border-color:#2271b1;color:#fff}
.anap-chk:focus-visible + .anap-daybtn{outline:2px solid #2271b1;outline-offset:1px}
.anap-time{display:flex;align-items:center;gap:4px;flex:1 1 auto;min-width:0;opacity:.4;pointer-events:none}
.anap-chk:checked ~ .anap-time{opacity:1;pointer-events:auto}
.anap-time select{flex:1 1 0;min-width:0;height:32px;min-height:32px;line-height:30px;padding:0 20px 0 6px}
.anap-weekly{margin-top:10px;display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.anap-weekly input{width:64px}

/* source switch */
.anap-seg{display:inline-flex;border:1px solid #2271b1;border-radius:6px;overflow:hidden;margin:0 0 12px}
.anap-seg label{padding:7px 16px;cursor:pointer;color:#2271b1;font-weight:600;background:#fff;user-select:none}
.anap-r-rss:checked ~ .anap-seg .l-rss,.anap-r-nd:checked ~ .anap-seg .l-nd{background:#2271b1;color:#fff}
.anap-r:focus-visible ~ .anap-seg{outline:2px solid #2271b1;outline-offset:2px}
.anap-r-rss:checked ~ .anap-src-nd{display:none}
.anap-r-nd:checked ~ .anap-src-rss{display:none}
.anap-nd{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.anap-nd label{display:block;font-weight:600;margin-bottom:2px}
.anap-nd input,.anap-nd select{width:100%}

#anap-save{position:sticky;bottom:0;background:#f0f0f1;border-top:1px solid #dcdcde;z-index:9;padding:4px 0}
#anap-save .submit{margin:0;padding:6px 0}

@media (max-width:782px){
  #anap-tabs .nav-tab{flex:1 1 45%;text-align:center;padding:10px 6px}
  .anap-wrap input[type=text],.anap-wrap input[type=number],.anap-wrap input[type=password],.anap-wrap select{font-size:16px;min-height:40px}
  .anap-time select{height:40px}
  .anap-wrap .button{min-height:40px;line-height:38px}
  .anap-card-head .button,.anap-box .button,#anap-save .button{flex:1 1 40%}
  .anap-box .button,#anap-save .button{width:100%}
  .anap-seg{display:flex;width:100%}
  .anap-seg label{flex:1;text-align:center}
  .anap-wrap .form-table td input[type=text],.anap-wrap .form-table td input[type=number]{width:100%}
}
</style>
        <div class="wrap anap-wrap">
          <h1>AI News Auto Poster</h1>
          <?php if (isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>Settings save ho gayi.</p></div>'; ?>
          <?php if (isset($_GET['preset'])) echo '<div class="notice notice-success is-dismissible"><p>7-category schedule lag gaya (9 AM, 3 PM, 7 PM). Neeche overview dekho. Din ki limit 3 set ho gayi hai.</p></div>'; ?>
          <?php if (isset($_GET['preset_err'])) echo '<div class="notice notice-error is-dismissible"><p>Is preset ke liye <strong>exactly 7 categories ON</strong> honi chahiye. Abhi ' . (int)$_GET['preset_err'] . ' ON hain. ON/OFF theek karke dobara dabao.</p></div>'; ?>
          <?php if (isset($_GET['planned'])) echo '<div class="notice notice-success is-dismissible"><p>Auto-plan lag gaya. Neeche overview aur har category ka din/time dekho, aur jo time badalna ho badal ke Save karo.</p></div>'; ?>
          <?php if (isset($_GET['ran'])) echo '<div class="notice notice-info is-dismissible"><p>Test run complete. "Log" tab mein dekho.</p></div>'; ?>

          <h2 class="nav-tab-wrapper" id="anap-tabs">
            <?php foreach ($tabs as $k => $l): ?>
              <a href="#" data-tab="<?php echo esc_attr($k); ?>" class="nav-tab<?php echo $k === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html($l); ?></a>
            <?php endforeach; ?>
          </h2>

          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="anap_save">
            <input type="hidden" name="anap_tab" id="anap_tab" value="<?php echo esc_attr($tab); ?>">
            <?php wp_nonce_field('anap_save'); ?>
            <button type="submit" class="screen-reader-text" tabindex="-1" aria-hidden="true">Save</button><!-- Enter dabane par normal Save ho, Auto-plan nahi -->

            <!-- ===== 1. API ===== -->
            <div class="anap-panel" data-panel="api"<?php echo $show('api'); ?>>
              <h2>API Settings</h2>
              <table class="form-table">
                <tr><th>Auto-posting ON</th><td><label><input type="checkbox" name="<?php echo esc_attr($n); ?>[enabled]" value="1" <?php checked($o['enabled']); ?>> Enabled (band karne par kuch bhi auto-post nahi hoga)</label></td></tr>
                <tr><th>Primary provider</th><td>
                  <select name="<?php echo esc_attr($n); ?>[provider]">
                    <option value="gemini" <?php selected($o['provider'], 'gemini'); ?>>Google Gemini</option>
                    <option value="groq" <?php selected($o['provider'], 'groq'); ?>>Groq</option>
                  </select>
                  <label style="margin-left:12px"><input type="checkbox" name="<?php echo esc_attr($n); ?>[fallback]" value="1" <?php checked($o['fallback']); ?>> Sab keys fail hone par doosre provider pe switch karo</label></td></tr>
                <tr><th>Gemini API keys</th><td>
                  <textarea name="<?php echo esc_attr($n); ?>[gemini_keys]" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder="Ek line mein ek key"><?php echo esc_textarea($o['gemini_keys']); ?></textarea>
                  <p class="description">Saved keys: <strong><?php echo count(self::parse_keys($o['gemini_keys'])); ?></strong> &mdash; free key: aistudio.google.com/apikey</p>
                  Model: <input type="text" name="<?php echo esc_attr($n); ?>[gemini_model]" value="<?php echo esc_attr($o['gemini_model']); ?>" class="regular-text"></td></tr>
                <tr><th>Groq API keys</th><td>
                  <textarea name="<?php echo esc_attr($n); ?>[groq_keys]" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder="Ek line mein ek key"><?php echo esc_textarea($o['groq_keys']); ?></textarea>
                  <p class="description">Saved keys: <strong><?php echo count(self::parse_keys($o['groq_keys'])); ?></strong> &mdash; free key: console.groq.com/keys</p>
                  Model: <input type="text" name="<?php echo esc_attr($n); ?>[groq_model]" value="<?php echo esc_attr($o['groq_model']); ?>" class="regular-text"></td></tr>
              </table>
              <h2>NewsData.io API Keys</h2>
              <table class="form-table">
                <tr><th>NewsData.io keys</th><td>
                  <textarea name="<?php echo esc_attr($n); ?>[newsdata_keys]" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder="Ek line mein ek key (pub_xxxxxxxx...)"><?php echo esc_textarea($o['newsdata_keys']); ?></textarea>
                  <p class="description">Saved keys: <strong><?php echo count(self::parse_keys($o['newsdata_keys'])); ?></strong> &mdash; free key: newsdata.io &rarr; Sign up &rarr; Dashboard. Ek se zyada keys rotate hoti hain, aur ek key ki limit khatam hone par agli key use hoti hai.</p></td></tr>
              </table>
            </div>

            <!-- ===== 2. CONTENT ===== -->
            <div class="anap-panel" data-panel="content"<?php echo $show('content'); ?>>
              <h2>Content &amp; Posting</h2>
              <table class="form-table">
                <tr><th>Article language</th><td><input type="text" name="<?php echo esc_attr($n); ?>[language]" value="<?php echo esc_attr($o['language']); ?>"> <span class="description">Hindi, English, Hinglish...</span></td></tr>
                <tr><th>Post status</th><td>
                  <select name="<?php echo esc_attr($n); ?>[status]">
                    <option value="publish" <?php selected($o['status'], 'publish'); ?>>Publish</option>
                    <option value="draft" <?php selected($o['status'], 'draft'); ?>>Draft (pehle review karo)</option>
                    <option value="pending" <?php selected($o['status'], 'pending'); ?>>Pending review</option>
                  </select></td></tr>
                <tr><th>Din ka max (sab categories mila ke)</th><td><input type="number" min="1" max="30" name="<?php echo esc_attr($n); ?>[per_day]" value="<?php echo (int)$o['per_day']; ?>">
                  <span class="description">Ek din mein itne se zyada article nahi banenge. Auto-plan bhi isi limit ke hisab se din baantta hai.</span></td></tr>
                <tr><th>Images</th><td><label><input type="checkbox" name="<?php echo esc_attr($n); ?>[use_images]" value="1" <?php checked($o['use_images']); ?>> Source ki image sirf <strong>featured image</strong> banao (article ke andar nahi), credit ke saath</label></td></tr>
                <tr><th>Default RSS Feeds</th><td><textarea name="<?php echo esc_attr($n); ?>[feeds]" rows="4" class="large-text code"><?php echo esc_textarea($o['feeds']); ?></textarea>
                  <p class="description">Ek line mein ek URL. Ye sirf unn categories ke liye use hoti hain jinki "Category Schedule" tab mein apni feeds khaali hain.</p></td></tr>
              </table>
            </div>

            <!-- ===== 3. SCHEDULE ===== -->
            <div class="anap-panel" data-panel="schedule"<?php echo $show('schedule'); ?>>
              <h2>Category-wise Schedule &amp; Source</h2>
              <p><strong>Site ka time abhi:</strong> <?php echo esc_html(current_time('d M Y, h:i A')); ?> (<?php echo esc_html(wp_timezone_string()); ?>).
                Schedule isi time ke hisab se chalega. Galat ho to Settings &rarr; General &rarr; Timezone mein <code>Asia/Kolkata</code> chuno.</p>
              <p class="description">Har category ke liye har din ka alag time chuno (AM/PM mein). Jis din tick nahi hoga, us din us category ka article nahi banega. Article time ke 15 minute ke andar post hota hai.</p>

              <?php $mx = self::week_matrix($o); $cap = (int)$o['per_day']; ?>
              <h3>Hafte ka overview</h3>
              <div class="anap-scroll"><table class="widefat striped anap-overview">
                <thead><tr><th style="width:70px">Din</th><th style="width:90px">Articles</th><th>Kaun si category, kab</th></tr></thead>
                <tbody>
                <?php $tot = 0; $clash = false; foreach ($dn as $i => $l): $cnt = count($mx[$i]); $tot += $cnt;
                    $tc = []; foreach ($mx[$i] as $e) $tc[$e[1]] = ($tc[$e[1]] ?? 0) + 1; ?>
                  <tr>
                    <td><strong><?php echo esc_html($l); ?></strong></td>
                    <td><?php echo $cnt > $cap ? '<span style="color:#b32d2e;font-weight:600">' . $cnt . ' (limit ' . $cap . ' se zyada)</span>' : $cnt; ?></td>
                    <td><?php $parts = [];
                        foreach ($mx[$i] as $e) {
                            $same = $tc[$e[1]] > 1; if ($same) $clash = true;
                            $parts[] = esc_html($e[0]) . ' <code' . ($same ? ' style="background:#fcdede;color:#b32d2e"' : '') . '>' . esc_html(self::fmt12($e[1])) . '</code>';
                        }
                        echo $parts ? implode(' &nbsp;|&nbsp; ', $parts) : '&mdash;'; ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><th>Total</th><th colspan="2"><?php echo (int)$tot; ?> articles / hafta (din ki limit: <?php echo (int)$cap; ?>)</th></tr></tfoot>
              </table></div>
              <?php if ($clash) echo '<p style="color:#b32d2e"><strong>Dhyan:</strong> lal time wali categories ka same din same time hai. Unme se kisi ka time badal do.</p>'; ?>
              <p class="description">Overview <strong>last saved</strong> settings ka hai. Badlav karke Save dabao to update hoga.</p>

              <div class="anap-box"><div class="anap-box-text"><strong>Auto-plan:</strong> har category ke box mein "Hafte mein kitne article" likho (0 = auto-plan mat karo), phir ye button dabao. Plugin sabke din aur <strong>alag-alag time</strong> khud bhar dega. Uske baad tum koi bhi din ya time badal sakte ho.<br><strong>7 category preset:</strong> exactly 7 categories ON karo, phir ye button dabao. Roz 3 article (9 AM, 3 PM, 7 PM) lagenge, ek category ek din mein ek hi baar, aur uska time har baar alag.
                </div><button type="submit" class="button button-primary" name="anap_autoplan" value="1">Auto-plan banao</button><button type="submit" class="button" name="anap_preset7" value="1">7 category preset: 9 AM · 3 PM · 7 PM</button></div>

              <?php
              $hours = range(1, 12);
              $dfl = ['on' => 0, 'feeds' => '', 'sched' => [], 'weekly' => 0, 'src' => 'rss', 'nd_cat' => 'top', 'nd_country' => 'in', 'nd_lang' => 'hi', 'nd_q' => ''];
              ?>
              <div class="anap-tools">
                <button type="button" class="button" id="anap-openall">Sab kholo</button>
                <button type="button" class="button" id="anap-closeall">Sab band karo</button>
              </div>
              <?php foreach ($cats as $cat):
                  $cid = (int)$cat->term_id;
                  $c = array_merge($dfl, $o['cats'][$cid] ?? []);
                  $k = $n . '[cats][' . $cid . ']';
                  $closed = (empty($c['on']) && empty($c['sched']));
                  $sum = [];
                  foreach ((array)$c['sched'] as $d => $t) $sum[] = $dn[$d] . ' ' . self::fmt12($t);
                  ?>
                <div class="anap-card<?php echo $closed ? ' is-closed' : ''; ?>">
                  <div class="anap-card-head">
                    <h3><?php echo esc_html($cat->name); ?><span class="anap-badge"><?php echo $c['src'] === 'newsdata' ? 'NewsData.io' : 'RSS'; ?></span></h3>
                    <label class="anap-switch"><input type="checkbox" name="<?php echo esc_attr($k); ?>[on]" value="1" <?php checked(!empty($c['on'])); ?>><span class="trk"></span><span>ON</span></label>
                    <button type="button" class="button anap-edit"><?php echo $closed ? 'Edit ▾' : 'Band karo ▴'; ?></button>
                    <button type="submit" class="button anap-test" name="anap_test_cat" value="<?php echo (int)$cid; ?>">Save + Test</button>
                    <p class="anap-sum"><?php echo $sum ? esc_html(implode('  •  ', $sum)) : 'Abhi koi din set nahi hai'; ?></p>
                  </div>
                  <div class="anap-body">
                    <div class="anap-sec">
                      <h4>1. Kab post karna hai</h4>
                      <p class="anap-hint">Jis din article chahiye us din ke button par tap karo (neela ho jayega), phir uska time chuno.</p>
                      <div class="anap-days">
                      <?php foreach ($dn as $i => $l):
                          $has = isset($c['sched'][$i]);
                          $t = $has ? $c['sched'][$i] : '09:00';
                          list($hh, $mm) = array_map('intval', explode(':', $t));
                          $ap = $hh >= 12 ? 'PM' : 'AM'; $h12 = ($hh % 12) ?: 12;
                          $kk = $k . '[sched][' . $i . ']';
                          $did = 'anap-d-' . $cid . '-' . $i;
                          $mins = range(0, 55, 5); if (!in_array($mm, $mins)) { $mins[] = $mm; sort($mins); } ?>
                        <div class="anap-day">
                          <input type="checkbox" class="anap-chk" id="<?php echo esc_attr($did); ?>" name="<?php echo esc_attr($kk); ?>[on]" value="1" <?php checked($has); ?>>
                          <label class="anap-daybtn" for="<?php echo esc_attr($did); ?>"><?php echo esc_html($l); ?></label>
                          <div class="anap-time">
                            <select name="<?php echo esc_attr($kk); ?>[h]" aria-label="Hour"><?php foreach ($hours as $h): ?><option value="<?php echo (int)$h; ?>" <?php selected($h12, $h); ?>><?php echo (int)$h; ?></option><?php endforeach; ?></select>
                            <span>:</span>
                            <select name="<?php echo esc_attr($kk); ?>[m]" aria-label="Minute"><?php foreach ($mins as $mi): ?><option value="<?php echo (int)$mi; ?>" <?php selected($mm, $mi); ?>><?php echo sprintf('%02d', $mi); ?></option><?php endforeach; ?></select>
                            <select name="<?php echo esc_attr($kk); ?>[ap]" aria-label="AM/PM"><option value="AM" <?php selected($ap, 'AM'); ?>>AM</option><option value="PM" <?php selected($ap, 'PM'); ?>>PM</option></select>
                          </div>
                        </div>
                      <?php endforeach; ?>
                      </div>
                      <div class="anap-weekly">
                        <span>Auto-plan ke liye: hafte mein</span>
                        <input type="number" min="0" max="7" name="<?php echo esc_attr($k); ?>[weekly]" value="<?php echo (int)$c['weekly']; ?>">
                        <span>article <span class="description">(0 = auto-plan mat karo)</span></span>
                      </div>
                    </div>

                    <div class="anap-sec">
                      <h4>2. Article kahan se aayenge</h4>
                      <input type="radio" class="anap-r anap-r-rss" id="anap-s-<?php echo (int)$cid; ?>-rss" name="<?php echo esc_attr($k); ?>[src]" value="rss" <?php checked($c['src'] !== 'newsdata'); ?>>
                      <input type="radio" class="anap-r anap-r-nd" id="anap-s-<?php echo (int)$cid; ?>-nd" name="<?php echo esc_attr($k); ?>[src]" value="newsdata" <?php checked($c['src'] === 'newsdata'); ?>>
                      <div class="anap-seg">
                        <label class="l-rss" for="anap-s-<?php echo (int)$cid; ?>-rss">RSS Feeds</label>
                        <label class="l-nd" for="anap-s-<?php echo (int)$cid; ?>-nd">NewsData.io</label>
                      </div>
                      <div class="anap-src-rss">
                        <p class="anap-hint">Ek line mein ek feed URL. Khaali chhodo to "Content &amp; Posting" tab ki Default feeds use hongi.</p>
                        <textarea name="<?php echo esc_attr($k); ?>[feeds]" rows="3" class="large-text code"><?php echo esc_textarea($c['feeds']); ?></textarea>
                      </div>
                      <div class="anap-src-nd">
                        <p class="anap-hint">NewsData.io API key "API Keys" tab mein daalo.</p>
                        <div class="anap-nd">
                          <div><label>Category</label>
                            <select name="<?php echo esc_attr($k); ?>[nd_cat]">
                              <?php foreach (self::NDCATS as $nc): ?><option value="<?php echo esc_attr($nc); ?>" <?php selected($c['nd_cat'], $nc); ?>><?php echo esc_html($nc); ?></option><?php endforeach; ?>
                            </select></div>
                          <div><label>Country</label><input type="text" name="<?php echo esc_attr($k); ?>[nd_country]" value="<?php echo esc_attr($c['nd_country']); ?>" placeholder="in, us, gb"></div>
                          <div><label>Language</label><input type="text" name="<?php echo esc_attr($k); ?>[nd_lang]" value="<?php echo esc_attr($c['nd_lang']); ?>" placeholder="hi, en"></div>
                          <div><label>Keyword (optional)</label><input type="text" name="<?php echo esc_attr($k); ?>[nd_q]" value="<?php echo esc_attr($c['nd_q']); ?>" placeholder="jaise: cricket"></div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>

            <div id="anap-save"<?php echo $tab === 'log' ? ' style="display:none"' : ''; ?>><?php submit_button('Save Settings'); ?></div>
          </form>

          <!-- ===== 4. LOG ===== -->
          <div class="anap-panel" data-panel="log"<?php echo $show('log'); ?>>
            <h2>Log</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
              <input type="hidden" name="action" value="anap_clearlog">
              <?php wp_nonce_field('anap_clearlog'); submit_button('Log clear karo', 'secondary', 'submit', false); ?>
            </form>
            <div class="anap-scroll"><table class="widefat striped" style="margin-top:12px"><thead><tr><th style="width:160px">Time</th><th>Message</th></tr></thead><tbody>
            <?php if (!$log) echo '<tr><td colspan="2">Abhi kuch nahi.</td></tr>';
            foreach (array_reverse($log) as $l) echo '<tr><td>' . esc_html($l[0]) . '</td><td>' . wp_kses_post($l[1]) . '</td></tr>'; ?>
            </tbody></table></div>
          </div>
        </div>
        <script>
        (function () {
            var tabs = document.querySelectorAll('#anap-tabs .nav-tab');
            var panels = document.querySelectorAll('.anap-panel');
            var save = document.getElementById('anap-save');
            var hid = document.getElementById('anap_tab');
            function show(t) {
                tabs.forEach(function (a) { a.classList.toggle('nav-tab-active', a.dataset.tab === t); });
                panels.forEach(function (p) { p.style.display = p.dataset.panel === t ? '' : 'none'; });
                if (save) save.style.display = (t === 'log') ? 'none' : '';
                if (hid) hid.value = t;
            }
            function setCard(c, open) {
                c.classList.toggle('is-closed', !open);
                var b = c.querySelector('.anap-edit');
                if (b) b.textContent = open ? 'Band karo \u25B4' : 'Edit \u25BE';
            }
            document.querySelectorAll('.anap-edit').forEach(function (b) {
                b.addEventListener('click', function () {
                    var c = b.closest('.anap-card');
                    setCard(c, c.classList.contains('is-closed'));
                });
            });
            var oa = document.getElementById('anap-openall'), ca = document.getElementById('anap-closeall');
            if (oa) oa.addEventListener('click', function () { document.querySelectorAll('.anap-card').forEach(function (c) { setCard(c, true); }); });
            if (ca) ca.addEventListener('click', function () { document.querySelectorAll('.anap-card').forEach(function (c) { setCard(c, false); }); });
            tabs.forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); show(a.dataset.tab); }); });
        })();
        </script>
        <?php
    }

    public static function save() {
        if (!current_user_can('manage_options')) wp_die('No access');
        check_admin_referer('anap_save');
        $in = isset($_POST[self::OPT]) ? wp_unslash($_POST[self::OPT]) : [];
        $clean = self::sanitize($in);
        if (!empty($_POST['anap_preset7'])) {
            $on = [];
            foreach ($clean['cats'] as $id => $c) if (!empty($c['on'])) $on[] = $id;
            if (count($on) !== 7) {
                update_option(self::OPT, $clean, false);
                wp_safe_redirect(admin_url('edit.php?page=anap&preset_err=' . count($on) . '&tab=schedule')); exit;
            }
            $clean['cats']    = self::preset7($clean, $on);
            $clean['per_day'] = 3;
            update_option(self::OPT, $clean, false);
            wp_safe_redirect(admin_url('edit.php?page=anap&preset=1&tab=schedule')); exit;
        }
        if (!empty($_POST['anap_autoplan'])) {
            $clean['cats'] = self::autoplan($clean);
            update_option(self::OPT, $clean, false);
            wp_safe_redirect(admin_url('edit.php?page=anap&planned=1&tab=schedule')); exit;
        }
        update_option(self::OPT, $clean, false);
        if (!empty($_POST['anap_test_cat'])) {
            @set_time_limit(300);
            $o = self::opts();
            if (!self::parse_keys($o['gemini_keys']) && !self::parse_keys($o['groq_keys'])) self::log('Koi API key set nahi hai.');
            else self::process_cat($o, (int)$_POST['anap_test_cat']);
            wp_safe_redirect(admin_url('edit.php?page=anap&ran=1&tab=log')); exit;
        }
        $t = isset($_POST['anap_tab']) ? sanitize_key($_POST['anap_tab']) : 'api';
        if (!in_array($t, ['api', 'content', 'schedule'], true)) $t = 'api';
        wp_safe_redirect(admin_url('edit.php?page=anap&saved=1&tab=' . $t)); exit;
    }

    public static function clear_log() {
        if (!current_user_can('manage_options')) wp_die('No access');
        check_admin_referer('anap_clearlog');
        update_option(self::LOG, [], false);
        wp_safe_redirect(admin_url('edit.php?page=anap&tab=log')); exit;
    }

    public static function log($msg) {
        $log = get_option(self::LOG, []);
        $log[] = [current_time('Y-m-d H:i:s'), $msg];
        update_option(self::LOG, array_slice($log, -60), false);
    }

    /* ---------- Cron: category-wise schedule ---------- */
    private static function posts_today() {
        $q = new WP_Query([
            'post_type' => 'post', 'post_status' => ['publish', 'draft', 'pending', 'future'],
            'meta_key' => '_anap_source_url', 'fields' => 'ids', 'posts_per_page' => -1,
            'date_query' => [['after' => 'today midnight', 'inclusive' => true]],
        ]);
        return $q->post_count;
    }

    public static function cron_run() {
        $o = self::opts();
        if (!$o['enabled'] || !$o['cats']) return;
        if (!self::parse_keys($o['gemini_keys']) && !self::parse_keys($o['groq_keys'])) return;
        @set_time_limit(300);

        $now   = new DateTime('now', wp_timezone());
        $today = $now->format('Y-m-d');
        $dow   = (int)$now->format('N');
        $all   = get_option(self::SLOTS, []);
        $slots = [$today => (is_array($all) && isset($all[$today])) ? $all[$today] : []];

        $due = [];
        foreach ($o['cats'] as $cid => $c) {
            if (empty($c['on'])) continue;
            $times = isset($c['sched'][$dow]) ? [$c['sched'][$dow]] : [];
            foreach ($times as $t) {
                list($h, $m) = explode(':', $t);
                $slot = clone $now; $slot->setTime((int)$h, (int)$m, 0);
                $diff = $now->getTimestamp() - $slot->getTimestamp();
                if ($diff < 0 || $diff > 4 * 3600) continue;          // time aa gaya, par 4 ghante se purana nahi
                $key = $cid . '|' . $t;
                if (($slots[$today][$key] ?? 0) >= 3) continue;        // ho gaya ya 3 baar try ho chuka
                $due[] = ['ts' => $slot->getTimestamp(), 'cid' => (int)$cid, 'key' => $key];
            }
        }
        if (!$due) { update_option(self::SLOTS, $slots, false); return; }
        if (self::posts_today() >= $o['per_day']) { update_option(self::SLOTS, $slots, false); return; }

        usort($due, function ($a, $b) { return $a['ts'] <=> $b['ts']; });
        $d = $due[0];                                                   // ek run mein ek hi article
        $slots[$today][$d['key']] = ($slots[$today][$d['key']] ?? 0) + 1;
        update_option(self::SLOTS, $slots, false);
        if (self::process_cat($o, $d['cid'])) {
            $slots[$today][$d['key']] = 99;
            update_option(self::SLOTS, $slots, false);
        }
    }

    private static function rss_articles($feeds, $seen, $cname) {
        $out = [];
        foreach (preg_split('/\r?\n/', $feeds) as $url) {
            $url = trim($url);
            if (!$url) continue;
            $feed = fetch_feed($url);
            if (is_wp_error($feed)) { self::log('[' . esc_html($cname) . '] Feed error: ' . esc_html($url) . ' - ' . esc_html($feed->get_error_message())); continue; }
            foreach ($feed->get_items(0, 10) as $it) {
                $link = $it->get_permalink();
                if (!$link || isset($seen[md5($link)])) continue;
                $img = '';
                $enc = $it->get_enclosure();
                if ($enc && $enc->get_link() && strpos((string)$enc->get_type(), 'image') !== false) $img = $enc->get_link();
                $out[] = ['link' => $link, 'title' => wp_strip_all_tags($it->get_title()), 'text' => wp_strip_all_tags($it->get_content()), 'image' => $img, 'ts' => (int)$it->get_date('U')];
            }
        }
        return $out;
    }

    private static function newsdata_articles($o, $c, $seen, $cname) {
        $keys = self::parse_keys($o['newsdata_keys']);
        if (!$keys) { self::log('[' . esc_html($cname) . '] NewsData.io API key set nahi hai (API Keys tab).'); return []; }
        $params = ['language' => $c['nd_lang'], 'country' => $c['nd_country'], 'category' => $c['nd_cat']];
        if (!empty($c['nd_q'])) $params['q'] = $c['nd_q'];
        $idx = (int)get_option('anap_idx_newsdata', 0) % count($keys);
        update_option('anap_idx_newsdata', $idx + 1, false);
        for ($i = 0; $i < count($keys); $i++) {
            $key = $keys[($idx + $i) % count($keys)];
            $res = wp_remote_get('https://newsdata.io/api/1/latest?' . http_build_query($params + ['apikey' => $key]), ['timeout' => 30]);
            if (is_wp_error($res)) { self::log('[' . esc_html($cname) . '] NewsData error: ' . esc_html($res->get_error_message())); continue; }
            $code = wp_remote_retrieve_response_code($res);
            $j = json_decode(wp_remote_retrieve_body($res), true);
            if ($code !== 200 || ($j['status'] ?? '') !== 'success') {
                $msg = is_array($j['results'] ?? null) ? ($j['results']['message'] ?? '') : '';
                self::log('[' . esc_html($cname) . '] NewsData key fail (...' . esc_html(substr($key, -4)) . '): HTTP ' . $code . ' ' . esc_html($msg) . ' &rarr; agli key try kar raha hoon');
                continue;
            }
            $out = [];
            foreach ((array)($j['results'] ?? []) as $r) {
                $link = $r['link'] ?? '';
                if (!$link || isset($seen[md5($link)])) continue;
                $desc = trim(wp_strip_all_tags((string)($r['description'] ?? '')));
                $cont = trim(wp_strip_all_tags((string)($r['content'] ?? '')));
                if ($cont === '' || stripos($cont, 'ONLY AVAILABLE') !== false) $cont = '';
                $out[] = [
                    'link'  => $link,
                    'title' => wp_strip_all_tags((string)($r['title'] ?? '')),
                    'text'  => $cont !== '' ? $cont : $desc,
                    'image' => (string)($r['image_url'] ?? ''),
                    'ts'    => strtotime(($r['pubDate'] ?? '') . ' UTC') ?: time(),
                ];
            }
            return $out;
        }
        return [];
    }

    public static function process_cat($o, $cid) {
        $cat = get_category($cid);
        $cname = ($cat && !is_wp_error($cat)) ? $cat->name : ('#' . $cid);
        $c = $o['cats'][$cid] ?? [];
        $seen = get_option(self::SEEN, []);

        if (($c['src'] ?? 'rss') === 'newsdata') {
            $c = array_merge(['nd_cat' => 'top', 'nd_country' => 'in', 'nd_lang' => 'hi', 'nd_q' => ''], $c);
            $candidates = self::newsdata_articles($o, $c, $seen, $cname);
        } else {
            $feeds = trim($c['feeds'] ?? '') !== '' ? $c['feeds'] : $o['feeds'];
            $candidates = self::rss_articles($feeds, $seen, $cname);
        }
        if (!$candidates) { self::log('[' . esc_html($cname) . '] Koi naya article nahi mila.'); return false; }
        usort($candidates, function ($a, $b) { return $b['ts'] <=> $a['ts']; });

        $tries = 0;
        foreach ($candidates as $art) {
            if ($tries++ >= 3) break;
            $ok = self::handle_item($art, $o, $cid);
            $seen[md5($art['link'])] = time();
            if (count($seen) > 800) $seen = array_slice($seen, -500, null, true);
            update_option(self::SEEN, $seen, false);
            if ($ok) return true;
        }
        return false;
    }

    /* ---------- Core ---------- */
    private static function handle_item($art, $o, $cid) {
        $link  = $art['link'];
        $title = $art['title'];
        $host  = preg_replace('/^www\./', '', parse_url($link, PHP_URL_HOST));

        $rss_text = $art['text'];
        $page = self::fetch_page($link);
        $text = mb_strlen($page['text']) > 400 ? $page['text'] : $rss_text;
        if (mb_strlen($text) < 100) { self::log('Content bahut chhota, skip: ' . esc_html($title)); return false; }
        $text = mb_substr($text, 0, 8000);

        $ai = self::call_ai($o, $title, $text, $host);
        if (is_wp_error($ai)) { self::log('AI error: ' . esc_html($ai->get_error_message())); return false; }

        $content = wp_kses_post($ai['content']);
        $content = preg_replace('/<figure\b[^>]*>.*?<\/figure>/is', '', $content);   // article ke andar koi image nahi
        $content = preg_replace('/<img\b[^>]*>/i', '', $content);

        // Image
        $img_url = $page['image'] ?: $art['image'];

        $img_credit = ($o['use_images'] && $img_url) ? ' | Image credit: ' . esc_html($host) : '';
        $credit_src = sprintf('<p><em>Source: <a href="%s" target="_blank" rel="nofollow noopener">%s</a>%s</em></p>', esc_url($link), esc_html($host), $img_credit);

        /* ----- SEO: focus keyword har jagah ensure karo (Rank Math checks) ----- */
        $slug = strtolower(preg_replace('/[^a-z0-9\-]+/', '', str_replace([' ', '_'], '-', remove_accents((string)($ai['slug'] ?? '')))));
        $slug = trim(preg_replace('/-+/', '-', $slug), '-');

        $kw = trim(wp_strip_all_tags((string)($ai['focus_keyword'] ?? '')));
        $kw_slug = self::slugify($kw);
        if ($kw === '' || $kw_slug === '') {              // keyword English nahi mila -> slug ke pehle words se
            $kw_slug = implode('-', array_slice(explode('-', $slug), 0, 3));
            $kw = str_replace('-', ' ', $kw_slug);
        }
        // URL mein keyword (sabse pehle)
        if ($kw_slug !== '' && strpos('-' . $slug . '-', '-' . $kw_slug . '-') === false) $slug = $kw_slug . '-' . $slug;
        $slug = implode('-', array_slice(explode('-', trim($slug, '-')), 0, 9));
        if (strlen($slug) < 3) $slug = 'news-' . date('Ymd-His');

        // Title mein keyword
        $title_final = sanitize_text_field($ai['title']);
        if (mb_stripos($title_final, $kw) === false) $title_final = $kw . ': ' . $title_final;

        // Meta description mein keyword (max 160)
        $meta_desc = trim(wp_strip_all_tags((string)($ai['meta_description'] ?? '')));
        if ($meta_desc === '') $meta_desc = wp_strip_all_tags((string)($ai['excerpt'] ?? ''));
        if (mb_stripos($meta_desc, $kw) === false) $meta_desc = $kw . ': ' . $meta_desc;
        if (mb_strlen($meta_desc) > 160) $meta_desc = rtrim(mb_substr($meta_desc, 0, 157)) . '...';

        // Content ke shuru (pehle 10%) mein keyword
        $plain = wp_strip_all_tags($content);
        $pos = mb_stripos($plain, $kw);
        if ($pos === false || $pos > max(60, mb_strlen($plain) * 0.09)) {
            if (preg_match('/<p>/i', $content)) $content = preg_replace('/<p>/i', '<p><strong>' . esc_html($kw) . '</strong>: ', $content, 1);
            else $content = '<p><strong>' . esc_html($kw) . '</strong>: ' . $content . '</p>';
        }

        // Tags (focus keyword pehla tag)
        $tags = array_values(array_filter(array_map('sanitize_text_field', (array)($ai['tags'] ?? []))));
        array_unshift($tags, $kw);
        $tags = array_slice(array_unique($tags), 0, 7);

        $post_id = wp_insert_post([
            'post_name'    => $slug,
            'post_title'   => $title_final,
            'post_content' => $content . $credit_src,
            'post_excerpt' => sanitize_text_field($ai['excerpt'] ?? ''),
            'post_status'  => $o['status'],
            'post_category'=> [$cid],
            'tags_input'   => $tags,
        ], true);
        if (is_wp_error($post_id)) { self::log('Post error: ' . esc_html($post_id->get_error_message())); return false; }
        update_post_meta($post_id, '_anap_source_url', esc_url_raw($link));

        // SEO plugin fields: Rank Math + Yoast + AIOSEO
        update_post_meta($post_id, '_anap_meta_desc', $meta_desc);
        update_post_meta($post_id, 'rank_math_focus_keyword', $kw);
        update_post_meta($post_id, 'rank_math_title', $title_final . ' %sep% %sitename%');
        update_post_meta($post_id, 'rank_math_description', $meta_desc);
        update_post_meta($post_id, '_yoast_wpseo_focuskw', $kw);
        update_post_meta($post_id, '_yoast_wpseo_title', $title_final . ' %%sep%% %%sitename%%');
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_desc);
        update_post_meta($post_id, '_aioseo_title', $title_final);
        update_post_meta($post_id, '_aioseo_description', $meta_desc);

        if ($o['use_images'] && $img_url) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $caption = 'Image credit: ' . $host;
            $att = media_sideload_image(esc_url_raw($img_url), $post_id, $caption, 'id');
            if (!is_wp_error($att)) {
                wp_update_post(['ID' => $att, 'post_excerpt' => $caption]);
                set_post_thumbnail($post_id, $att);
            } else {
                self::log('Image fail: ' . esc_html($att->get_error_message()));
            }
        }
        self::log('Posted: <a href="' . esc_url(get_edit_post_link($post_id)) . '">' . esc_html($title_final) . '</a> | keyword: <strong>' . esc_html($kw) . '</strong> | words: ' . self::word_count($content) . ' | slug: ' . esc_html($slug) . ' | source: ' . esc_html($host));
        return true;
    }

    private static function fetch_page($url) {
        $out = ['text' => '', 'image' => ''];
        $r = wp_remote_get($url, ['timeout' => 20, 'user-agent' => 'Mozilla/5.0 (compatible; ANAP/1.0)']);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) return $out;
        $html = wp_remote_retrieve_body($r);
        if (preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m) ||
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/i', $html, $m)) {
            $out['image'] = html_entity_decode($m[1]);
        }
        if (class_exists('DOMDocument')) {
            libxml_use_internal_errors(true);
            $d = new DOMDocument();
            $d->loadHTML('<?xml encoding="utf-8" ?>' . $html);
            $parts = [];
            foreach ($d->getElementsByTagName('p') as $p) {
                $t = trim($p->textContent);
                if (mb_strlen($t) > 60) $parts[] = $t;
            }
            $out['text'] = implode("\n", $parts);
            libxml_clear_errors();
        }
        return $out;
    }

    private static function build_queue($o) {
        $q = [];
        $order = $o['provider'] === 'groq' ? ['groq', 'gemini'] : ['gemini', 'groq'];
        if (!$o['fallback']) $order = [$order[0]];
        foreach ($order as $prov) {
            $keys = self::parse_keys($o[$prov . '_keys']);
            if (!$keys) continue;
            $idx = (int)get_option('anap_idx_' . $prov, 0) % count($keys);
            update_option('anap_idx_' . $prov, $idx + 1, false);   // har run mein agli key
            for ($i = 0; $i < count($keys); $i++) $q[] = [$prov, $keys[($idx + $i) % count($keys)]];
        }
        return $q;
    }

    public static function slugify($t) {
        $t = strtolower(remove_accents((string)$t));
        $t = preg_replace('/[^a-z0-9]+/', '-', $t);
        return trim($t, '-');
    }

    public static function word_count($html) {
        $t = trim(wp_strip_all_tags((string)$html));
        return $t === '' ? 0 : count(preg_split('/\s+/u', $t));
    }

    private static function run_prompt($o, $prompt) {
        $queue = self::build_queue($o);
        if (!$queue) return new WP_Error('nokey', 'Koi API key available nahi.');
        $last = null;
        foreach ($queue as [$prov, $key]) {
            $r = self::request($prov, $key, $o[$prov . '_model'], $prompt);
            if (!is_wp_error($r)) return $r;
            $last = $r;
            self::log('Key fail (' . $prov . ' ...' . esc_html(substr($key, -4)) . '): ' . esc_html($r->get_error_message()) . ' &rarr; agli key try kar raha hoon');
        }
        return $last;
    }

    private static function json_spec($o) {
        return "Return ONLY valid JSON with these keys: "
          . "\"focus_keyword\" (the main SEO keyword: 2-3 words, ENGLISH, e.g. 'Delhi pollution' or 'Budget 2027'; it must be a phrase that appears literally in the headline and article), "
          . "\"title\" (catchy original headline in {$o['language']} that STARTS WITH or clearly contains the exact focus_keyword), "
          . "\"slug\" (URL permalink in ENGLISH only: lowercase a-z 0-9 and hyphens, 3-7 words, MUST START with the focus_keyword words, e.g. 'delhi-pollution-aqi-severe'), "
          . "\"content\" (HTML body, 650-800 words), "
          . "\"excerpt\" (1-2 sentence summary), "
          . "\"meta_description\" (SEO meta description in {$o['language']}, 140-155 characters, contains the exact focus_keyword, no quotes), "
          . "\"tags\" (array of 4-6 short relevant tags in {$o['language']}).";
    }

    private static function call_ai($o, $title, $text, $host) {
        $rules = "Content rules: the exact focus_keyword MUST appear in the FIRST sentence of the first paragraph, in at least one <h2> subheading, and 4-6 times naturally across the article (keyword density about 1%). "
          . "Write 650-800 words: use <p> paragraphs, 3-4 <h2> subheadings, a short <ul> 'Key Takeaways' list, and a short FAQ section (2-3 questions as <h3> with <p> answers). "
          . "Use only the facts given in the source text plus widely-known general background; do NOT invent facts, quotes, names or numbers. "
          . "Do NOT include any images or <img> tags. HTML only, no <html>/<body>.";
        $prompt = "You are an SEO news editor. Rewrite the following news story completely in your own words in {$o['language']}. Do NOT copy sentences. Neutral, accurate tone.\n"
          . $rules . "\n" . self::json_spec($o)
          . "\n\nORIGINAL HEADLINE: {$title}\nSOURCE: {$host}\nORIGINAL TEXT:\n{$text}";

        $r = self::run_prompt($o, $prompt);
        if (is_wp_error($r)) return $r;

        // 600 words se kam ho to ek baar expand karo
        if (self::word_count($r['content']) < 600) {
            $p2 = "Expand the following article to 700-800 words in {$o['language']}. Add more explanation, context, implications, a 'Key Takeaways' <ul> and a short FAQ, but do NOT invent facts. "
              . "Keep the same focus_keyword, title, slug and meta_description. The focus_keyword must stay in the first sentence, in a subheading and 4-6 times overall. No images.\n"
              . self::json_spec($o) . "\n\nCURRENT ARTICLE JSON:\n" . wp_json_encode($r, JSON_UNESCAPED_UNICODE)
              . "\n\nORIGINAL TEXT (for facts):\n" . mb_substr($text, 0, 5000);
            $r2 = self::run_prompt($o, $p2);
            if (!is_wp_error($r2) && self::word_count($r2['content']) > self::word_count($r['content'])) $r = $r2;
        }
        return $r;
    }

    private static function request($prov, $key, $model, $prompt) {
        if ($prov === 'groq') {
            $res = wp_remote_post('https://api.groq.com/openai/v1/chat/completions', [
                'timeout' => 120,
                'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'],
                'body' => wp_json_encode([
                    'model' => $model,
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                    'response_format' => ['type' => 'json_object'],
                    'temperature' => 0.6,
                    'max_tokens' => 6000,
                ]),
            ]);
            $path = function ($j) { return $j['choices'][0]['message']['content'] ?? ''; };
        } else {
            $res = wp_remote_post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'timeout' => 120,
                'headers' => ['x-goog-api-key' => $key, 'Content-Type' => 'application/json'],
                'body' => wp_json_encode([
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.6],
                ]),
            ]);
            $path = function ($j) { return $j['candidates'][0]['content']['parts'][0]['text'] ?? ''; };
        }
        if (is_wp_error($res)) return $res;
        $code = wp_remote_retrieve_response_code($res);
        $j = json_decode(wp_remote_retrieve_body($res), true);
        if ($code !== 200) return new WP_Error('api', 'HTTP ' . $code . ' ' . ($j['error']['message'] ?? 'API error'));
        $raw = trim(preg_replace('/^```(?:json)?|```$/m', '', $path($j)));
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['title']) || empty($data['content'])) return new WP_Error('parse', 'AI ka response parse nahi hua.');
        return $data;
    }
}
ANAP::init();
