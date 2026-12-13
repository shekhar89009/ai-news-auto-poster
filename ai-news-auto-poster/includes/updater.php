<?php
/**
 * Self-hosted updater: WordPress ke "Update" button ke saath kaam karta hai.
 * Ye file sirf GitHub / apne server se distribute hone wale build mein rakho.
 * wordpress.org par submit karte waqt is file ko hata do (wordpress.org custom updater allow nahi karta).
 *
 * update.json ka URL yahan set karo (ya wp-config.php mein define('ANAP_UPDATE_JSON', '...'); karo).
 */
if (!defined('ABSPATH')) exit;

if (!defined('ANAP_UPDATE_JSON')) {
    define('ANAP_UPDATE_JSON', 'https://raw.githubusercontent.com/shekhar89009/ai-news-auto-poster/main/update.json');
}

class ANAP_Updater {
    private $basename;
    private $slug;
    private $version;
    private $cache_key = 'anap_remote_update';

    public function __construct() {
        $this->basename = plugin_basename(ANAP_FILE);
        $this->slug     = dirname($this->basename);
        $this->version  = ANAP_VERSION;

        if (strpos(ANAP_UPDATE_JSON, 'shekhar89009') !== false) return;   // abhi configure nahi hua

        add_filter('pre_set_site_transient_update_plugins', [$this, 'inject']);
        add_filter('plugins_api', [$this, 'info'], 20, 3);
        add_filter('upgrader_source_selection', [$this, 'fix_dir'], 10, 4);
        add_action('upgrader_process_complete', [$this, 'purge'], 10, 2);
        add_filter('plugin_action_links_' . $this->basename, [$this, 'links']);
        add_action('admin_post_anap_check_update', [$this, 'manual_check']);
        add_action('admin_notices', [$this, 'notice']);
    }

    /** update.json padho (6 ghante cache) */
    private function remote() {
        $c = get_site_transient($this->cache_key);
        if ($c !== false) return $c ?: null;

        $data = null;
        $r = wp_remote_get(ANAP_UPDATE_JSON, ['timeout' => 10, 'headers' => ['Accept' => 'application/json']]);
        if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
            $j = json_decode(wp_remote_retrieve_body($r), true);
            if (is_array($j) && !empty($j['version']) && !empty($j['download_url']) && strpos($j['download_url'], 'https://') === 0) {
                $data = $j;
            }
        }
        set_site_transient($this->cache_key, $data ?: 0, $data ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
        return $data;
    }

    public function inject($transient) {
        if (!is_object($transient)) return $transient;
        $r = $this->remote();

        $item = (object)[
            'id'           => $this->basename,
            'slug'         => $this->slug,
            'plugin'       => $this->basename,
            'new_version'  => $this->version,
            'url'          => $r['homepage'] ?? '',
            'package'      => '',
            'requires'     => $r['requires'] ?? '',
            'requires_php' => $r['requires_php'] ?? '',
        ];
        if (!empty($r['tested'])) $item->tested = $r['tested'];

        if ($r && version_compare($r['version'], $this->version, '>')) {
            $item->new_version = $r['version'];
            $item->package     = $r['download_url'];
            $transient->response[$this->basename] = $item;
            unset($transient->no_update[$this->basename]);
        } else {
            unset($transient->response[$this->basename]);
            $transient->no_update[$this->basename] = $item;
        }
        return $transient;
    }

    /** "View details" popup */
    public function info($res, $action, $args) {
        if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== $this->slug) return $res;
        $r = $this->remote();
        if (!$r) return $res;
        return (object)[
            'name'          => 'AI News Auto Poster',
            'slug'          => $this->slug,
            'version'       => $r['version'],
            'author'        => $r['author'] ?? '',
            'homepage'      => $r['homepage'] ?? '',
            'requires'      => $r['requires'] ?? '',
            'requires_php'  => $r['requires_php'] ?? '',
            'tested'        => $r['tested'] ?? '',
            'last_updated'  => $r['last_updated'] ?? '',
            'download_link' => $r['download_url'],
            'sections'      => [
                'description' => wp_kses_post($r['description'] ?? ''),
                'changelog'   => wp_kses_post($r['changelog'] ?? ''),
            ],
        ];
    }

    /** GitHub zip ke folder ka naam galat ho to sahi folder naam kar do, warna WP naya plugin samajh leta hai */
    public function fix_dir($source, $remote_source, $upgrader, $hook_extra) {
        global $wp_filesystem;
        if (empty($hook_extra['plugin']) || $hook_extra['plugin'] !== $this->basename) return $source;
        $new = trailingslashit($remote_source) . $this->slug . '/';
        if (untrailingslashit($source) === untrailingslashit($new)) return $source;
        if ($wp_filesystem && $wp_filesystem->move($source, $new, true)) return $new;
        return $source;
    }

    public function purge($upgrader, $options) {
        if (!empty($options['type']) && $options['type'] === 'plugin' && !empty($options['plugins']) && in_array($this->basename, (array)$options['plugins'], true)) {
            delete_site_transient($this->cache_key);
        }
    }

    public function links($links) {
        $url = wp_nonce_url(admin_url('admin-post.php?action=anap_check_update'), 'anap_check_update');
        $links[] = '<a href="' . esc_url($url) . '">Check for updates</a>';
        return $links;
    }

    public function manual_check() {
        if (!current_user_can('update_plugins')) wp_die('No access');
        check_admin_referer('anap_check_update');
        delete_site_transient($this->cache_key);
        delete_site_transient('update_plugins');
        wp_update_plugins();
        wp_safe_redirect(admin_url('plugins.php?anap_checked=1'));
        exit;
    }

    public function notice() {
        if (!empty($_GET['anap_checked']) && current_user_can('update_plugins')) {
            echo '<div class="notice notice-info is-dismissible"><p>AI News Auto Poster: update check ho gaya. Naya version hoga to "Update now" link plugin ke neeche dikhega.</p></div>';
        }
    }
}
