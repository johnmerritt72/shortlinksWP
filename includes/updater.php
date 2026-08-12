<?php
/**
 * Self-hosted updates from GitHub releases.
 *
 * WordPress's update machinery is a set of filters, so a plugin distributed
 * outside wordpress.org can plug straight into it: the Plugins screen shows
 * "new version available", "View details" works, and one-click update and
 * auto-updates behave exactly as they do for a directory plugin.
 *
 * This is deliberately hand-rolled rather than vendoring the usual
 * plugin-update-checker library, for the same reason lib/qr.php was written
 * from scratch: a vendored dependency is one more thing to keep patched, and
 * the useful part here is about a hundred lines. If the edge cases it covers
 * (private repos, branch-mode updates, license gating) ever matter, swapping
 * that library in replaces this file and nothing else.
 *
 * Cutting a release:
 *
 *   1. Bump the Version header and SLWP_VERSION in shortlinks-wp.php.
 *   2. Tag it, e.g. v0.2.0, and publish a GitHub release from that tag.
 *   3. Attach a zip built with a shortlinks-wp/ top-level folder.
 *
 * Step 3 is optional but preferred. GitHub's auto-generated source zip has a
 * top folder named after the repo and commit -- shortlinksWP-a1b2c3d -- which
 * would install the plugin into the wrong directory. slwp_update_fix_source()
 * corrects that on the way in, so the fallback still works; attaching a
 * properly built asset just avoids relying on the repair.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** owner/repo on github.com. */
const SLWP_GH_REPO = 'johnmerritt72/shortlinksWP';

/** How long a successful release lookup is reused. */
const SLWP_UPDATE_TTL = 12 * HOUR_IN_SECONDS;

/** How long to back off after a failed one, so a broken API is not hammered. */
const SLWP_UPDATE_RETRY = 2 * HOUR_IN_SECONDS;

add_filter('site_transient_update_plugins', 'slwp_check_for_update');
add_filter('plugins_api', 'slwp_update_details', 20, 3);
add_filter('upgrader_source_selection', 'slwp_update_fix_source', 10, 4);
add_action('upgrader_process_complete', 'slwp_update_flush', 10, 0);

/**
 * The latest published release, or null.
 *
 * Cached in a transient because this filter runs on every read of the update
 * transient, and GitHub allows only 60 unauthenticated API calls per hour per
 * IP. A failed lookup is cached too, as an explicit marker, so an outage costs
 * one request every couple of hours rather than one per page load.
 */
function slwp_latest_release()
{
    $cached = get_site_transient('slwp_latest_release');

    if ($cached === 'none') {
        return null;
    }
    if (is_array($cached)) {
        return $cached;
    }

    $response = wp_remote_get(
        'https://api.github.com/repos/' . SLWP_GH_REPO . '/releases/latest',
        [
            'timeout' => 10,
            'headers' => [
                // GitHub rejects API requests that do not identify themselves.
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'shortlinks-wp/' . SLWP_VERSION . '; ' . home_url('/'),
            ],
        ]
    );

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        set_site_transient('slwp_latest_release', 'none', SLWP_UPDATE_RETRY);
        return null;
    }

    $release = json_decode(wp_remote_retrieve_body($response), true);

    if (!is_array($release) || empty($release['tag_name'])) {
        set_site_transient('slwp_latest_release', 'none', SLWP_UPDATE_RETRY);
        return null;
    }

    // Prefer an attached zip over GitHub's generated source archive: an asset
    // can be built with the correct top-level folder name.
    $package = isset($release['zipball_url']) ? $release['zipball_url'] : '';
    if (!empty($release['assets']) && is_array($release['assets'])) {
        foreach ($release['assets'] as $asset) {
            if (!empty($asset['browser_download_url'])
                && substr($asset['name'], -4) === '.zip') {
                $package = $asset['browser_download_url'];
                break;
            }
        }
    }

    $data = [
        // Tags are conventionally v0.2.0; the version itself is not.
        'version'   => ltrim((string)$release['tag_name'], 'vV'),
        'package'   => $package,
        'url'       => isset($release['html_url']) ? $release['html_url'] : '',
        'notes'     => isset($release['body']) ? (string)$release['body'] : '',
        'published' => isset($release['published_at']) ? $release['published_at'] : '',
    ];

    set_site_transient('slwp_latest_release', $data, SLWP_UPDATE_TTL);

    return $data;
}

/**
 * Tell WordPress whether an update is waiting.
 *
 * Populating no_update as well as response matters: without it the "Enable
 * auto-updates" link does not appear on the Plugins screen.
 */
function slwp_check_for_update($transient)
{
    if (!is_object($transient)) {
        return $transient;
    }

    $plugin  = plugin_basename(SLWP_FILE);
    $slug    = dirname($plugin);
    $release = slwp_latest_release();

    if (!$release || $release['package'] === '') {
        return $transient;
    }

    $item = (object)[
        'id'          => 'github.com/' . SLWP_GH_REPO,
        'slug'        => $slug,
        'plugin'      => $plugin,
        'new_version' => $release['version'],
        'url'         => $release['url'],
        'package'     => $release['package'],
        'icons'       => [],
        'banners'     => [],
        'tested'      => get_bloginfo('version'),
        'requires_php' => '7.4',
    ];

    if (version_compare($release['version'], SLWP_VERSION, '>')) {
        $transient->response[$plugin] = $item;
        unset($transient->no_update[$plugin]);
    } else {
        $transient->no_update[$plugin] = $item;
        unset($transient->response[$plugin]);
    }

    return $transient;
}

/**
 * Fill the "View details" modal, which would otherwise 404 against
 * wordpress.org looking for a plugin that was never listed there.
 */
function slwp_update_details($result, $action, $args)
{
    if ($action !== 'plugin_information') {
        return $result;
    }

    $slug = dirname(plugin_basename(SLWP_FILE));
    if (empty($args->slug) || $args->slug !== $slug) {
        return $result;
    }

    $release = slwp_latest_release();
    if (!$release) {
        return $result;
    }

    $notes = trim($release['notes']);

    return (object)[
        'name'          => 'Short Links',
        'slug'          => $slug,
        'version'       => $release['version'],
        'author'        => '<a href="https://github.com/johnmerritt72">John Merritt</a>',
        'homepage'      => 'https://github.com/' . SLWP_GH_REPO,
        'download_link' => $release['package'],
        'requires'      => '5.6',
        'requires_php'  => '7.4',
        'tested'        => get_bloginfo('version'),
        'last_updated'  => $release['published'],
        'sections'      => [
            'description' => 'Root-level short links with printable QR codes and click tracking. '
                . 'Slugs resolve only after WordPress has found nothing at the URL, so your own '
                . 'content always wins.',
            'changelog'   => $notes !== ''
                ? wpautop(wp_kses_post($notes))
                : '<p>See the <a href="' . esc_url($release['url']) . '">release notes on GitHub</a>.</p>',
        ],
    ];
}

/**
 * Normalize the extracted folder name before WordPress installs it.
 *
 * GitHub's generated source zip unpacks to repo-commit (shortlinksWP-a1b2c3d),
 * and WordPress installs a plugin into whatever the extracted folder is
 * called. Left alone that would land the update beside the existing copy under
 * a new name, deactivating the plugin. Renaming it to the folder already in
 * use makes the update land in place.
 */
function slwp_update_fix_source($source, $remote_source, $upgrader, $hook_extra = null)
{
    global $wp_filesystem;

    $plugin = plugin_basename(SLWP_FILE);

    if (empty($hook_extra['plugin']) || $hook_extra['plugin'] !== $plugin) {
        return $source;
    }
    if (!$wp_filesystem) {
        return $source;
    }

    $desired = trailingslashit($remote_source) . dirname($plugin);

    if (untrailingslashit($source) === $desired) {
        return $source;
    }

    if (!$wp_filesystem->move(untrailingslashit($source), $desired, true)) {
        return new WP_Error(
            'slwp_rename_failed',
            'Could not rename the downloaded folder to match the installed plugin.'
        );
    }

    return trailingslashit($desired);
}

/** Drop the cached release so the new version is not re-offered. */
function slwp_update_flush()
{
    delete_site_transient('slwp_latest_release');
}
