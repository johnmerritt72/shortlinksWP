<?php
/**
 * Plugin Name:       Short Links
 * Plugin URI:        https://github.com/johnmerritt72/shortlinksWP
 * Description:       Root-level short links with printable QR codes and click tracking. Slugs resolve only after WordPress has found nothing at the URL, so your own content always wins.
 * Version:           0.1.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            John Merritt
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SLWP_VERSION', '0.1.0');

// Bumped whenever the schema changes; slwp_maybe_upgrade() compares it against
// the stored value on every load so updates apply without a reactivation.
define('SLWP_DB_VERSION', 1);

define('SLWP_FILE', __FILE__);
define('SLWP_DIR', plugin_dir_path(__FILE__));

require_once SLWP_DIR . 'includes/schema.php';
require_once SLWP_DIR . 'includes/helpers.php';
require_once SLWP_DIR . 'includes/resolver.php';

if (is_admin()) {
    require_once SLWP_DIR . 'includes/admin.php';
}

// Update checks happen on admin screens and from the wp_version_check cron
// job, so the front end never needs to carry this.
if (is_admin() || wp_doing_cron()) {
    require_once SLWP_DIR . 'includes/updater.php';
}

// The QR encoder (includes/qr.php) is deliberately not loaded here. It is a
// few hundred lines of lookup tables that only the ?qr page needs, so it is
// required on demand in slwp_render_qr_page().

register_activation_hook(__FILE__, 'slwp_activate');
add_action('plugins_loaded', 'slwp_maybe_upgrade');
