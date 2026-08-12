<?php
/**
 * Front-end resolver.
 *
 * The whole design rests on one decision: we only look at a URL after
 * WordPress has run its main query and found nothing there. Posts, pages,
 * categories and every other kind of WP content therefore win automatically,
 * and a short link can never shadow something you publish later. Publish a
 * page at a path a short link already uses and the page starts working, while
 * the short link visibly stops -- the opposite of a silent breakage.
 *
 * Registering a rewrite rule with add_rewrite_rule(..., 'top') would be the
 * other way to catch these URLs. It is not used, because a catch-all at the
 * top of the rewrite array reintroduces exactly the shadowing problem this
 * design exists to avoid.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Priority 1 matters. redirect_canonical() and wp_old_slug_redirect() both
 * hook template_redirect at the default 10, and redirect_guess_404_permalink()
 * will happily send /myslug off to whichever post has a vaguely similar name.
 * Running first means our slugs are resolved before core starts guessing.
 */
add_action('template_redirect', 'slwp_resolve', 1);

function slwp_resolve()
{
    if (!is_404()) {
        return;
    }

    // $wp->request is the path WordPress actually tried to resolve, already
    // relative to the site's home path -- which keeps this correct on installs
    // that live in a subdirectory.
    $request = isset($GLOBALS['wp']->request) ? (string)$GLOBALS['wp']->request : '';
    $slug    = trim($request, '/');

    if ($slug === '' || !slwp_slug_is_valid($slug)) {
        return;
    }

    $link = slwp_get_link_by_slug($slug);

    // Nothing of ours here either: let WordPress render its own 404, exactly
    // as it would if this plugin were not installed.
    if (!$link || (int)$link->is_active !== 1) {
        return;
    }

    // Both sides are 'Y-m-d H:i:s' in the site's timezone, so a plain string
    // comparison is chronologically correct and needs no timezone arithmetic.
    if (!empty($link->expires_at) && $link->expires_at <= current_time('mysql')) {
        return;
    }

    // Tell page caches to leave this request alone. Without it a cached copy
    // can serve the response and the click never reaches us again.
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();

    if (isset($_GET['qr'])) {
        if (!slwp_opt('qr_public') && !current_user_can('manage_options')) {
            return; // stays a 404 for the public
        }
        require_once SLWP_DIR . 'includes/qr-page.php';
        slwp_render_qr_page($link);
    }

    slwp_record_click($link);

    $type = (int)$link->redirect_type === 301 ? 301 : 302;

    wp_redirect($link->destination, $type, 'Short Links');
    exit;
}

/**
 * Fetch one link row by slug.
 *
 * The column collation is case-insensitive, so /MyLink and /mylink resolve to
 * the same record.
 */
function slwp_get_link_by_slug($slug)
{
    global $wpdb;
    $table = slwp_table('links');

    return $wpdb->get_row(
        $wpdb->prepare("SELECT * FROM $table WHERE slug = %s LIMIT 1", $slug)
    );
}

/**
 * Record the visit.
 *
 * Tracking must never be able to break a redirect, so nothing in here is
 * allowed to be fatal and no return value is checked.
 */
function slwp_record_click($link)
{
    if (!slwp_opt('log_clicks')) {
        return;
    }

    global $wpdb;

    $ua      = isset($_SERVER['HTTP_USER_AGENT']) ? wp_unslash($_SERVER['HTTP_USER_AGENT']) : '';
    $referer = isset($_SERVER['HTTP_REFERER']) ? wp_unslash($_SERVER['HTTP_REFERER']) : '';
    $is_bot  = slwp_is_bot($ua) ? 1 : 0;
    $ip      = slwp_ip_for_storage(slwp_client_ip());
    $source  = slwp_click_source();
    $now     = current_time('mysql');

    $wpdb->insert(slwp_table('clicks'), [
        'link_id'    => (int)$link->id,
        'clicked_at' => $now,
        'ip_hash'    => $ip[0],
        'ip_display' => $ip[1],
        'user_agent' => slwp_clip($ua),
        'browser'    => slwp_browser_from_ua($ua),
        'referer'    => slwp_clip($referer),
        'is_bot'     => $is_bot,
        'source'     => $source,
    ]);

    // The denormalized counters are what the list screen sorts on, so they
    // only track the clicks you asked to have counted. click_count is the
    // total across both sources; qr_count is the QR subset of it.
    if ($is_bot && !slwp_opt('count_bots')) {
        return;
    }

    $links = slwp_table('links');

    if ($source === 'qr') {
        $sql = "UPDATE $links SET click_count = click_count + 1,
                       qr_count = qr_count + 1, last_clicked_at = %s WHERE id = %d";
    } else {
        $sql = "UPDATE $links SET click_count = click_count + 1,
                       last_clicked_at = %s WHERE id = %d";
    }

    $wpdb->query($wpdb->prepare($sql, $now, (int)$link->id));
}
