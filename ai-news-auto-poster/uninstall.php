<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

foreach (['anap_settings', 'anap_log', 'anap_seen', 'anap_slots', 'anap_idx_gemini', 'anap_idx_groq', 'anap_idx_newsdata'] as $opt) {
    delete_option($opt);
}
delete_site_transient('anap_remote_update');
wp_clear_scheduled_hook('anap_cron_event');
// Plugin ne jo posts banayi hain wo delete nahi hoti.
