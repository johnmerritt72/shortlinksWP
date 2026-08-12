# Short Links (WordPress plugin)

Root-level short links with printable QR codes and click tracking, for a site
that is already running WordPress.

```
https://example.com/CandyValley-AlyseNicole      redirects
https://example.com/CandyValley-AlyseNicole?qr   printable QR code
```

This is the WordPress sibling of the standalone
[shortlinks](../shortlinks) tool. The QR encoder is shared verbatim; almost
everything else is different, because WordPress already provides it.

## How root-level slugs stay safe

The plugin hooks `template_redirect` and only acts when `is_404()` is true —
that is, after WordPress has run its main query and found nothing at the URL.

That ordering is the whole design:

- **WordPress content always wins.** Posts, pages, categories, archives and
  anything a plugin registers resolve normally. Short links occupy only what
  is left over.
- **Collisions fail loudly, not silently.** Publish a page at a path a short
  link already uses and the page starts working while the link stops. The
  reverse — a short link quietly making a page unreachable — cannot happen.
- **No `.htaccess` changes at all.** Nothing to merge into WordPress's rewrite
  block, and nothing to lose when someone saves the permalink settings.

The obvious alternative, `add_rewrite_rule(..., 'top')`, is deliberately not
used: a catch-all at the top of the rewrite array reintroduces exactly the
shadowing problem this design exists to avoid.

The add/edit screen also checks the slug against existing posts, pages and
terms and refuses an obvious clash. That check is a convenience, not the
safety mechanism — the 404 hook is what makes collisions harmless, so a gap in
the check costs you a warning rather than a broken page.

## Install

1. Copy this folder into `wp-content/plugins/` (or zip it and upload it
   through Plugins → Add New → Upload).
2. Activate it. Both tables are created on activation, and a random
   `ip_hash_salt` is generated — there is no config file to edit.
3. **Short Links** appears in the admin menu.

Requires PHP 7.4+ and WordPress 5.6+. No Composer packages, no PHP extensions
beyond a stock install, no build step.

## Files

| Path | Purpose |
|---|---|
| `shortlinks-wp.php` | Plugin header, constants, bootstrap |
| `includes/schema.php` | `dbDelta` schema and the upgrade check |
| `includes/helpers.php` | Settings, slugs, URL validation, visitor info, cache purging |
| `includes/resolver.php` | The 404 hook, click recording, the redirect |
| `includes/qr-page.php` | The printable `?qr` page and SVG download |
| `includes/qr.php` | Self-contained QR encoder (copied unmodified) |
| `includes/admin.php` | Link list and add/edit form |
| `includes/stats.php` | Per-link statistics and CSV export |
| `includes/updater.php` | Update checks against GitHub releases |
| `uninstall.php` | Drops the tables when the plugin is deleted |

## Click tracking

Each visit is written to `{prefix}slwp_clicks`:

| Column | Holds |
|---|---|
| `clicked_at` | Timestamp, in the site's configured timezone |
| `source` | `direct` for an ordinary click, `qr` for a scan of the code |
| `ip_hash` / `ip_display` | Visitor identity, per the `ip_storage` setting |
| `browser` | Short browser name and version, e.g. `Chrome 117` |
| `user_agent` | The raw User-Agent header, clipped to 500 characters |
| `referer` | Referring URL, when the browser sends one |
| `is_bot` | Set for crawlers and link unfurlers |

`browser` is derived once at write time by `slwp_browser_from_ua()`, so the
stats are readable without picking a browser name out of a User-Agent string
by hand. The **Top browsers** panel on the stats screen is a plain `GROUP BY`
on that column with no parsing at read time. The raw header is stored
alongside it, so the value can be re-derived later.

Click on any link's slug or click count to open its stats: totals, a 30-day
web-versus-QR chart, top browsers and referrers, the 50 most recent clicks,
and a CSV export of the full history. Bot hits are recorded but kept out of
the totals unless `count_bots` is switched on; the CSV always includes them,
with an `is_bot` column to filter on elsewhere.

## Page caching

This is the one thing the plugin has to actively work around, and it is worth
understanding before you go live.

A full-page cache can store the 404 that a URL returned *before* its short
link existed. Once that copy is on disk, PHP is never reached, so no amount of
runtime code can intervene. Two defences are built in:

- `DONOTCACHEPAGE` is defined as soon as a slug matches, plus
  `nocache_headers()`. LiteSpeed Cache, WP Rocket, W3 Total Cache and WP Super
  Cache all honour it.
- Creating, editing, deleting or toggling a link fires `slwp_purge_caches()`,
  which calls each of those plugins' flush APIs.

If a brand-new link 404s once and then works after a purge, this is why. Worth
checking the site's 404 TTL setting too — LiteSpeed Cache in particular caches
404s by default.

## Settings

There is no settings screen yet. Defaults live in `slwp_opt()` in
`includes/helpers.php` and are stored in the `slwp_settings` option; anything
can be overridden through the `slwp_option` filter meanwhile:

```php
add_filter('slwp_option', function ($value, $key) {
    if ($key === 'qr_ecc') {
        return 'H';   // ~30% damage tolerance, for stickers and signage
    }
    return $value;
}, 10, 2);
```

Do not change `qr_source_param` or `qr_source_value` after codes have been
printed — existing codes would stop being counted as scans.

## Updates

The plugin is not in the wordpress.org directory, so it checks
[its own GitHub releases](https://github.com/johnmerritt72/shortlinksWP/releases)
instead. Sites running it get the normal "new version available" notice on the
Plugins screen, a working **View details** modal, one-click update and
auto-updates — the same experience as a directory plugin.

Lookups are cached for 12 hours (2 hours after a failure), because GitHub
allows only 60 unauthenticated API calls per hour per IP.

### Cutting a release

1. Bump **both** the `Version:` header and `SLWP_VERSION` in
   `shortlinks-wp.php`. They must match — the header is what an installed copy
   reports, and `SLWP_VERSION` is what the update check compares against.
2. Tag and publish a GitHub release. `v0.2.0` and `0.2.0` both work; the
   leading `v` is stripped.
3. Attach a zip whose top-level folder is `shortlinks-wp/`.

Step 3 is preferred rather than required. GitHub's auto-generated source zip
unpacks to a folder named after the repo and commit — `shortlinksWP-a1b2c3d` —
and WordPress installs a plugin into whatever the extracted folder is called,
which would deactivate the running copy by landing the update beside it under
a new name. `slwp_update_fix_source()` renames it on the way in so the
fallback works, but attaching a correctly built asset avoids relying on that
repair.

The release body becomes the changelog in the View details modal.

## Not built yet

- A settings screen for the values above. Use the `slwp_option` filter
  meanwhile.
- Bulk actions and pagination on the link list.

## About the QR encoder

`includes/qr.php` is byte-for-byte the same file as the standalone tool's
`lib/qr.php` — it has no framework dependencies, so it ported as a straight
copy. It is a from-scratch implementation validated against a Python
reference: ECC tables matching `segno` exactly, 575/575 Reed–Solomon blocks
verified, and 1064/1064 symbols round-tripped through `zxing-cpp` across
versions 1–22 and all four ECC levels.

Because it is a copy rather than a shared library, a fix in one repo has to be
carried to the other by hand. The file is stable and verified, so that is
expected to be rare.
