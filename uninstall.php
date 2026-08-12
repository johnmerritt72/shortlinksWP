<?php
/**
 * Runs when the plugin is deleted from the Plugins screen -- not on
 * deactivation, so switching it off temporarily keeps every link and click.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

$links  = $wpdb->prefix . 'slwp_links';
$clicks = $wpdb->prefix . 'slwp_clicks';

$wpdb->query("DROP TABLE IF EXISTS $clicks");
$wpdb->query("DROP TABLE IF EXISTS $links");

delete_option('slwp_settings');
delete_option('slwp_db_version');
