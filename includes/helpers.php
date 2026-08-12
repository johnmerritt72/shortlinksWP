<?php
/**
 * Settings, slugs, URL handling and visitor information.
 *
 * Most of this is ported from the standalone version. What is gone is
 * everything WordPress already does better: sessions, password hashing,
 * lockouts, CSRF tokens and HTML escaping all come from core now.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read one setting.
 *
 * Everything lives in a single option array so the whole configuration is one
 * row and one autoloaded cache entry.
 */
function slwp_opt($key, $default = null)
{
    static $defaults = [
        // Recording
        'log_clicks'      => true,
        'count_bots'      => false,
        'ip_storage'      => 'anonymize', // full | anonymize | hash | none
        'ip_hash_salt'    => '',          // generated on activation
        'trust_proxy'     => false,       // true only behind Cloudflare etc.

        // QR codes
        'qr_public'       => true,
        'qr_ecc'          => 'M',         // L | M | Q | H -- H for signage
        'qr_module_size'  => 8,
        'qr_source_param' => 'src',
        'qr_source_value' => 'qr',

        // Slugs
        'slug_length'     => 6,
    ];

    $settings = get_option('slwp_settings', []);

    if (array_key_exists($key, $settings) && $settings[$key] !== '') {
        $value = $settings[$key];
    } elseif (array_key_exists($key, $defaults)) {
        $value = $defaults[$key];
    } else {
        $value = $default;
    }

    /**
     * Filter any setting, so a site can override one from wp-config or a
     * theme without a settings screen existing yet.
     */
    return apply_filters('slwp_option', $value, $key);
}

/* -------------------------------------------------------------------------
 * Slugs
 * ---------------------------------------------------------------------- */

/** Characters that are safe in a path segment and easy to read aloud. */
function slwp_slug_is_valid($slug)
{
    return (bool)preg_match('/^[A-Za-z0-9._~-]{1,180}$/', $slug);
}

/**
 * Paths WordPress owns outright. The 404 hook means a collision here could
 * never actually shadow anything, but refusing them at creation time saves
 * someone from making a link that silently never fires.
 */
function slwp_reserved_slugs()
{
    return apply_filters('slwp_reserved_slugs', [
        'wp-admin', 'wp-content', 'wp-includes', 'wp-login.php', 'wp-json',
        'wp-cron.php', 'xmlrpc.php', 'wp-signup.php', 'wp-activate.php',
        'feed', 'rss', 'rss2', 'atom', 'comments', 'trackback', 'robots.txt',
        'sitemap.xml', 'sitemap_index.xml', 'favicon.ico',
        // WordPress reserved query terms -- using one as a slug confuses the
        // main query even when no post exists at that path.
        'author', 'category', 'tag', 'page', 'paged', 'year', 'monthnum',
        'day', 'hour', 'minute', 'second', 'attachment', 'embed', 'preview',
        'search', 'type', 'name', 'p', 's', 'cat',
    ]);
}

/**
 * Would WordPress itself serve something at this path?
 *
 * Best-effort only, and that is fine: the resolver runs on 404, so WordPress
 * wins any collision at runtime whether or not this spots it. A miss here
 * costs a warning, never a broken page.
 *
 * @return string Human-readable conflict description, or '' when clear.
 */
function slwp_wp_conflict($slug)
{
    foreach (slwp_reserved_slugs() as $reserved) {
        if (strcasecmp($slug, $reserved) === 0) {
            return 'WordPress reserves this path.';
        }
    }

    $post_id = url_to_postid(home_url('/' . $slug . '/'));
    if ($post_id) {
        return sprintf('A %s already lives at this path: "%s".',
            get_post_type($post_id), get_the_title($post_id));
    }

    $post = get_page_by_path($slug, OBJECT, get_post_types(['public' => true]));
    if ($post) {
        return sprintf('A %s already lives at this path: "%s".',
            $post->post_type, $post->post_title);
    }

    foreach (get_taxonomies(['public' => true]) as $taxonomy) {
        $term = get_term_by('slug', $slug, $taxonomy);
        if ($term) {
            return sprintf('A %s archive already lives at this path: "%s".',
                $taxonomy, $term->name);
        }
    }

    return '';
}

/**
 * Random slug, avoiding vowels (so it cannot spell anything unfortunate) and
 * the characters that get misread in handwriting: 0/O, 1/l/I.
 */
function slwp_random_slug($length = null)
{
    $length   = $length ? (int)$length : (int)slwp_opt('slug_length');
    $alphabet = '23456789bcdfghjkmnpqrstvwxyz';
    $max      = strlen($alphabet) - 1;
    $out      = '';

    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/** Pick a random slug that nothing else has claimed. */
function slwp_unique_slug()
{
    global $wpdb;
    $table = slwp_table('links');

    for ($tries = 0; $tries < 20; $tries++) {
        $slug  = slwp_random_slug();
        $taken = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $table WHERE slug = %s", $slug));
        if (!$taken && slwp_wp_conflict($slug) === '') {
            return $slug;
        }
    }

    // Effectively unreachable, but never hand back a colliding slug.
    return slwp_random_slug((int)slwp_opt('slug_length') + 4);
}

/**
 * Normalize and sanity-check a destination.
 *
 * @return array [normalizedUrl, errorMessage] -- exactly one is non-empty.
 */
function slwp_normalize_url($url)
{
    $url = trim((string)$url);

    if ($url === '') {
        return ['', 'Destination URL is required.'];
    }
    if (strlen($url) > 2000) {
        return ['', 'Destination URL is too long (2000 characters max).'];
    }

    if (!preg_match('~^https?://~i', $url)) {
        // Reject javascript:, data:, file: and friends outright. Anything else
        // without a scheme is assumed to be a bare hostname.
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $url)) {
            return ['', 'Only http:// and https:// destinations are allowed.'];
        }
        $url = 'https://' . $url;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return ['', 'That does not look like a valid URL.'];
    }

    $host = wp_parse_url($url, PHP_URL_HOST);
    if (!$host || strpos($host, '.') === false) {
        return ['', 'The destination needs a full domain name, e.g. example.com/page.'];
    }

    return [esc_url_raw($url), ''];
}

/* -------------------------------------------------------------------------
 * URLs and click source
 * ---------------------------------------------------------------------- */

/** Public short URL for a slug. */
function slwp_short_url($slug)
{
    return home_url('/' . rawurlencode($slug));
}

/**
 * The URL embedded in the QR code: the short link plus the marker that lets
 * the resolver tell a scan apart from an ordinary click.
 *
 * Changing qr_source_param or qr_source_value after codes have been printed
 * stops those codes counting as scans.
 */
function slwp_qr_target_url($slug)
{
    // add_query_arg does the encoding; pre-encoding here would double it.
    return add_query_arg(
        (string)slwp_opt('qr_source_param'),
        (string)slwp_opt('qr_source_value'),
        slwp_short_url($slug)
    );
}

/** 'qr' when the request carries the QR marker, otherwise 'direct'. */
function slwp_click_source()
{
    $param = (string)slwp_opt('qr_source_param');
    $value = (string)slwp_opt('qr_source_value');

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only marker
    return (isset($_GET[$param]) && $_GET[$param] === $value) ? 'qr' : 'direct';
}

/* -------------------------------------------------------------------------
 * Visitor information
 * ---------------------------------------------------------------------- */

function slwp_client_ip()
{
    if (slwp_opt('trust_proxy') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']));
        $ip    = trim($parts[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }

    $ip = isset($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

/** Mask the final octet (IPv4) or the interface half (IPv6). */
function slwp_anonymize_ip($ip)
{
    if (strpos($ip, ':') !== false) {
        $parts = explode(':', $ip);
        return implode(':', array_slice($parts, 0, 4)) . '::';
    }

    $parts = explode('.', $ip);
    if (count($parts) === 4) {
        $parts[3] = '0';
        return implode('.', $parts);
    }
    return '';
}

/**
 * Turn the visitor IP into the pair we actually store, honouring ip_storage.
 *
 * @return array [hashOrNull, displayOrNull]
 */
function slwp_ip_for_storage($ip)
{
    $mode = slwp_opt('ip_storage');

    if ($mode === 'none' || $ip === '') {
        return [null, null];
    }

    $hash = hash('sha256', slwp_opt('ip_hash_salt') . '|' . $ip);

    switch ($mode) {
        case 'full':
            return [$hash, $ip];
        case 'hash':
            return [$hash, null];
        case 'anonymize':
        default:
            return [$hash, slwp_anonymize_ip($ip)];
    }
}

/** Crude but effective user-agent screen for crawlers and link unfurlers. */
function slwp_is_bot($ua)
{
    if ($ua === '') {
        return true;
    }

    $pattern = '~(bot|crawl|spider|slurp|scrap|curl|wget|python-requests|libwww|okhttp|java/|go-http|'
        . 'headlesschrome|phantomjs|monitor|uptime|pingdom|facebookexternalhit|whatsapp|telegram|'
        . 'twitterbot|discordbot|slackbot|linkedinbot|embedly|preview|skypeuripreview|bingpreview)~i';

    return (bool)preg_match($pattern, $ua);
}

/**
 * Extract a concise browser name and version from a full User-Agent string,
 * so the stats table is readable without picking apart the raw header.
 *
 * The specific tokens have to be tested before the generic ones: Edge and
 * Opera both also claim to be Chrome, and CriOS is Chrome on iOS.
 *
 * @return string|null Something like "Chrome 117", or null when unreadable.
 */
function slwp_browser_from_ua($ua)
{
    $ua = trim((string)$ua);
    if ($ua === '') {
        return null;
    }

    if (preg_match('#\b(?:Edg|Edge)/([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('Edge ' . $m[1], 100);
    }
    if (preg_match('#\b(OPR|Opera)/([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('Opera ' . $m[2], 100);
    }
    if (preg_match('#\bCriOS/([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('Chrome iOS ' . $m[1], 100);
    }
    if (preg_match('#\bChrome/([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('Chrome ' . $m[1], 100);
    }
    if (preg_match('#\bFirefox/([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('Firefox ' . $m[1], 100);
    }
    if (preg_match('#\bVersion/([0-9\.]+).*Safari/#i', $ua, $m)) {
        return slwp_clip('Safari ' . $m[1], 100);
    }
    if (preg_match('#\bSafari/([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('Safari ' . $m[1], 100);
    }
    if (preg_match('#\bMSIE\s([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('IE ' . $m[1], 100);
    }
    if (preg_match('#Trident/.*rv:([0-9\.]+)#i', $ua, $m)) {
        return slwp_clip('IE ' . $m[1], 100);
    }

    // Fallback: the first product/version pair in the header.
    if (preg_match('#([A-Za-z]+)/([0-9\.]+)#', $ua, $m)) {
        return slwp_clip($m[1] . ' ' . $m[2], 100);
    }

    return null;
}

/** Trim a header value to the column width before storing it. */
function slwp_clip($value, $max = 500)
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

/* -------------------------------------------------------------------------
 * Page caching
 * ---------------------------------------------------------------------- */

/**
 * Ask every caching plugin we know of to drop what it has.
 *
 * Called after a link is created or edited. The failure this prevents: a
 * visitor hits /myslug before the link exists, the cache stores that 404, and
 * afterwards the redirect never runs because PHP is never reached.
 */
function slwp_purge_caches()
{
    if (function_exists('wp_cache_clear_cache')) {   // WP Super Cache
        wp_cache_clear_cache();
    }
    if (function_exists('rocket_clean_domain')) {    // WP Rocket
        rocket_clean_domain();
    }
    if (function_exists('w3tc_flush_all')) {         // W3 Total Cache
        w3tc_flush_all();
    }
    do_action('litespeed_purge_all');                // LiteSpeed Cache
}
