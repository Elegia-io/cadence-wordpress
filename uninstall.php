<?php
/**
 * Deleting the plugin removes the options and transients it wrote: the
 * connector keys and the ledgers. It also withdraws every offer of a page, which
 * a key issued after a reinstall could otherwise use. Nothing else (issue 48).
 *
 * THE OTHER `_cadence_*` POST META STAYS. It records which piece a post came from and
 * which key made it, on posts that stay.
 *
 * EVERY NAME IS MATCHED WHOLE. A prefix would also take another plugin's
 * `cadence_...` option.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function cadence_connector_uninstall_site(): void {
    global $wpdb;
    $names = $wpdb->get_col($wpdb->prepare(
        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('cadence_') . '%', $wpdb->esc_like('_transient_') . '%'));
    $ours = '/\A(?:cadence_connector_keys|cadence_connector_category|cadence_adopt_post_\d+|cadence_adopt_piece_[0-9a-f]{32}'
          . '|cadence_spent_[0-9a-f]{64}|_transient_(?:timeout_)?cadence_connector_(?:issued|released)_\d+)\z/';
    foreach (preg_grep($ours, $names) as $name) {
        delete_option($name);
    }
    delete_post_meta_by_key('_cadence_offered');
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site) {
        switch_to_blog($site);
        cadence_connector_uninstall_site();
        restore_current_blog();
    }
} else {
    cadence_connector_uninstall_site();
}
