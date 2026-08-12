<?php
/**
 * Database schema.
 *
 * Two tables, created through dbDelta() so that adding a column later is just
 * a matter of editing the CREATE TABLE below and bumping SLWP_DB_VERSION.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Full, prefixed name of one of our tables.
 *
 * @param string $name 'links' or 'clicks'
 */
function slwp_table($name)
{
    global $wpdb;
    return $wpdb->prefix . 'slwp_' . $name;
}

/**
 * Runs once, when the plugin is activated.
 */
function slwp_activate()
{
    slwp_install_schema();
    slwp_ensure_salt();

    update_option('slwp_db_version', SLWP_DB_VERSION);
}

/**
 * Make sure a visitor-hash salt exists.
 *
 * Generating it per install means there is no config file to edit and no
 * shipped default that every site would share. Checked on upgrade as well as
 * activation, so a site that somehow lost the option gets a new one rather
 * than hashing against an empty string.
 */
function slwp_ensure_salt()
{
    $settings = get_option('slwp_settings', []);

    if (empty($settings['ip_hash_salt'])) {
        $settings['ip_hash_salt'] = wp_generate_password(64, false, false);
        update_option('slwp_settings', $settings);
    }
}

/**
 * Applies the schema after an update, without needing a deactivate/reactivate.
 */
function slwp_maybe_upgrade()
{
    if ((int)get_option('slwp_db_version', 0) === SLWP_DB_VERSION) {
        return;
    }
    slwp_install_schema();
    slwp_ensure_salt();
    update_option('slwp_db_version', SLWP_DB_VERSION);
}

/**
 * Create or update the tables.
 *
 * dbDelta() is fussy about formatting -- one field per line, two spaces after
 * PRIMARY KEY, KEY rather than INDEX -- because it diffs this text against the
 * live table definition. Keep the layout below as it is.
 *
 * There is deliberately no FOREIGN KEY on clicks.link_id: dbDelta does not
 * understand constraints and would try to re-add it on every run. Deleting a
 * link removes its clicks explicitly instead, in slwp_delete_link().
 */
function slwp_install_schema()
{
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset = $wpdb->get_charset_collate();
    $links   = slwp_table('links');
    $clicks  = slwp_table('clicks');

    // 190 rather than 255 on the slug: utf8mb4 stores 4 bytes per character
    // and older InnoDB row formats cap an index at 767 bytes.
    $sql_links = "CREATE TABLE $links (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        slug varchar(190) NOT NULL,
        destination text NOT NULL,
        title varchar(255) DEFAULT NULL,
        notes text DEFAULT NULL,
        is_active tinyint(1) NOT NULL DEFAULT 1,
        redirect_type smallint(6) NOT NULL DEFAULT 302,
        expires_at datetime DEFAULT NULL,
        click_count bigint(20) unsigned NOT NULL DEFAULT 0,
        qr_count bigint(20) unsigned NOT NULL DEFAULT 0,
        last_clicked_at datetime DEFAULT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY slug (slug)
    ) $charset;";

    $sql_clicks = "CREATE TABLE $clicks (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        link_id bigint(20) unsigned NOT NULL,
        clicked_at datetime NOT NULL,
        ip_hash char(64) DEFAULT NULL,
        ip_display varchar(45) DEFAULT NULL,
        user_agent varchar(500) DEFAULT NULL,
        browser varchar(100) DEFAULT NULL,
        referer varchar(500) DEFAULT NULL,
        is_bot tinyint(1) NOT NULL DEFAULT 0,
        source varchar(10) NOT NULL DEFAULT 'direct',
        PRIMARY KEY  (id),
        KEY link_time (link_id, clicked_at),
        KEY link_source (link_id, source)
    ) $charset;";

    dbDelta($sql_links);
    dbDelta($sql_clicks);
}
