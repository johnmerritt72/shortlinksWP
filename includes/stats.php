<?php
/**
 * Per-link statistics: summary tiles, a 30-day chart, referrer and browser
 * breakdowns, the recent-click log, and CSV export of the whole click history.
 *
 * The chart is plain divs and inline CSS rather than a charting library --
 * thirty bars do not justify a dependency, and this way the screen has no
 * enqueued assets at all.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The bot filter, as a SQL fragment.
 *
 * Built from a setting rather than user input, so there is nothing here to
 * parameterize; the clicks are still recorded either way, just not counted.
 */
function slwp_bot_clause()
{
    return slwp_opt('count_bots') ? '' : ' AND is_bot = 0';
}

/* -------------------------------------------------------------------------
 * Actions (run on load, before any output)
 * ---------------------------------------------------------------------- */

/** Erase the click log for one link and zero its counters. */
function slwp_clear_clicks($id)
{
    global $wpdb;
    $links = slwp_table('links');

    $wpdb->delete(slwp_table('clicks'), ['link_id' => $id], ['%d']);
    $wpdb->query($wpdb->prepare(
        "UPDATE $links SET click_count = 0, qr_count = 0, last_clicked_at = NULL WHERE id = %d",
        $id
    ));
}

/**
 * Stream the full click history for one link as CSV. Never returns.
 *
 * Everything recorded is included -- bots and all -- because an export is for
 * analysis elsewhere, where the is_bot column can do the filtering.
 */
function slwp_export_csv($id)
{
    global $wpdb;

    $links = slwp_table('links');
    $slug  = $wpdb->get_var($wpdb->prepare("SELECT slug FROM $links WHERE id = %d", $id));
    if (!$slug) {
        wp_die('That short link no longer exists.');
    }

    $clicks = slwp_table('clicks');
    $rows   = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $clicks WHERE link_id = %d ORDER BY clicked_at DESC", $id
    ));

    $filename = 'clicks-' . preg_replace('/[^A-Za-z0-9._-]/', '', $slug)
        . '-' . current_datetime()->format('Ymd') . '.csv';

    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['clicked_at', 'source', 'visitor', 'is_bot', 'browser', 'referer', 'user_agent']);

    foreach ($rows as $c) {
        fputcsv($out, [
            $c->clicked_at,
            $c->source,
            $c->ip_display !== null ? $c->ip_display : '',
            $c->is_bot ? 'yes' : 'no',
            $c->browser !== null ? $c->browser : '',
            $c->referer !== null ? $c->referer : '',
            $c->user_agent !== null ? $c->user_agent : '',
        ]);
    }

    fclose($out);
    exit;
}

/* -------------------------------------------------------------------------
 * Screen
 * ---------------------------------------------------------------------- */

function slwp_render_stats()
{
    global $wpdb;

    $id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $links  = slwp_table('links');
    $clicks = slwp_table('clicks');

    $link = $wpdb->get_row($wpdb->prepare("SELECT * FROM $links WHERE id = %d", $id));
    if (!$link) {
        wp_die('That short link no longer exists.');
    }

    $bots_out = slwp_bot_clause();

    $summary = $wpdb->get_row($wpdb->prepare(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(source = 'qr'), 0) AS qr,
                COUNT(DISTINCT ip_hash) AS uniques,
                MIN(clicked_at) AS first_click
           FROM $clicks WHERE link_id = %d$bots_out", $id
    ));

    $bot_hits = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $clicks WHERE link_id = %d AND is_bot = 1", $id
    ));

    // Day boundaries come from current_datetime() so the site's timezone
    // governs the buckets, not whatever the MySQL server is set to.
    $now   = current_datetime();
    $since = $now->modify('-29 days')->format('Y-m-d 00:00:00');

    $daily = $wpdb->get_results($wpdb->prepare(
        "SELECT DATE(clicked_at) AS d, COUNT(*) AS c,
                COALESCE(SUM(source = 'qr'), 0) AS qr
           FROM $clicks WHERE link_id = %d AND clicked_at >= %s$bots_out
          GROUP BY DATE(clicked_at)", $id, $since
    ));

    $by_day = [];
    foreach ($daily as $row) {
        $by_day[$row->d] = ['total' => (int)$row->c, 'qr' => (int)$row->qr];
    }

    $series  = [];
    $peak    = 1;
    $total30 = 0;
    for ($i = 29; $i >= 0; $i--) {
        $day = $now->modify("-$i days")->format('Y-m-d');
        $d   = isset($by_day[$day]) ? $by_day[$day] : ['total' => 0, 'qr' => 0];

        $series[$day] = $d;
        $peak         = max($peak, $d['total']);
        $total30     += $d['total'];
    }

    $referrers = $wpdb->get_results($wpdb->prepare(
        "SELECT COALESCE(referer, '') AS referer, COUNT(*) AS c
           FROM $clicks WHERE link_id = %d$bots_out
          GROUP BY COALESCE(referer, '') ORDER BY c DESC LIMIT 10", $id
    ));

    // The reason the browser column exists: a straight GROUP BY, with no
    // User-Agent parsing at read time.
    $browsers = $wpdb->get_results($wpdb->prepare(
        "SELECT COALESCE(browser, '') AS browser, COUNT(*) AS c
           FROM $clicks WHERE link_id = %d$bots_out
          GROUP BY COALESCE(browser, '') ORDER BY c DESC LIMIT 10", $id
    ));

    $recent = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $clicks WHERE link_id = %d ORDER BY clicked_at DESC LIMIT 50", $id
    ));

    $short  = slwp_short_url($link->slug);
    $base   = admin_url('admin.php');
    $edit   = add_query_arg(['page' => 'slwp', 'view' => 'edit', 'id' => $id], $base);
    $export = wp_nonce_url(add_query_arg(['page' => 'slwp', 'slwp_action' => 'export', 'id' => $id], $base), 'slwp_export_' . $id);
    $web    = (int)$summary->total - (int)$summary->qr;
    ?>
    <style>
      .slwp-tiles { display:flex; flex-wrap:wrap; gap:1px; background:#dcdcde; border:1px solid #dcdcde; margin:0 0 1.5em; }
      .slwp-tile { flex:1 1 8em; background:#fff; padding:1em 1.2em; }
      .slwp-tile b { display:block; font-size:1.6em; line-height:1.2; font-weight:400; }
      .slwp-tile span { color:#646970; font-size:.85em; }
      .slwp-chart { display:flex; align-items:flex-end; gap:2px; height:120px;
                    padding:0 0 0 1px; border-bottom:1px solid #dcdcde; }
      .slwp-chart div { flex:1; display:flex; align-items:flex-end; height:100%; }
      .slwp-bar { width:100%; background:#2271b1; position:relative; min-height:0; }
      .slwp-bar i { position:absolute; left:0; right:0; bottom:0; background:#00786f; display:block; }
      .slwp-axis { display:flex; justify-content:space-between; color:#646970; font-size:.85em; padding-top:.4em; }
      .slwp-legend { font-weight:400; font-size:.8em; color:#646970; margin-left:.6em; }
      .slwp-legend i { display:inline-block; width:.7em; height:.7em; margin:0 .25em 0 .8em; vertical-align:baseline; }
      .slwp-cols { display:flex; flex-wrap:wrap; gap:1.5em; align-items:flex-start; }
      .slwp-cols > div { flex:1 1 22em; }
      .slwp-trunc { max-width:24em; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
      .slwp-dim td { color:#8c8f94; }
      .slwp-badge { background:#00786f; color:#fff; font-size:.75em; padding:.1em .45em; border-radius:2px; }
    </style>

    <div class="wrap">
      <h1 class="wp-heading-inline">/<?php echo esc_html($link->slug); ?></h1>
      <a href="<?php echo esc_url($edit); ?>" class="page-title-action">Edit</a>
      <a href="<?php echo esc_url($short . '?qr'); ?>" class="page-title-action" target="_blank" rel="noopener">QR code</a>
      <a href="<?php echo esc_url($export); ?>" class="page-title-action">Export CSV</a>
      <hr class="wp-header-end">

      <?php slwp_render_notices(); ?>

      <p class="description slwp-trunc" style="max-width:60em">
        <a href="<?php echo esc_url($link->destination); ?>" target="_blank" rel="noopener nofollow"><?php echo esc_html($link->destination); ?></a>
      </p>

      <div class="slwp-tiles">
        <div class="slwp-tile"><b><?php echo number_format_i18n((int)$summary->total); ?></b><span>total clicks</span></div>
        <div class="slwp-tile"><b><?php echo number_format_i18n($web); ?></b><span>web clicks</span></div>
        <div class="slwp-tile"><b><?php echo number_format_i18n((int)$summary->qr); ?></b><span>QR scans</span></div>
        <div class="slwp-tile"><b><?php echo $summary->uniques !== null ? number_format_i18n((int)$summary->uniques) : '&mdash;'; ?></b><span>unique visitors</span></div>
        <div class="slwp-tile"><b><?php echo number_format_i18n($total30); ?></b><span>last 30 days</span></div>
        <div class="slwp-tile"><b><?php echo number_format_i18n($bot_hits); ?></b><span>bot hits<?php echo slwp_opt('count_bots') ? '' : ' (excluded)'; ?></span></div>
      </div>

      <h2>Last 30 days
        <span class="slwp-legend"><i style="background:#2271b1"></i>web<i style="background:#00786f"></i>QR</span>
      </h2>
      <div class="slwp-chart">
        <?php foreach ($series as $day => $d) :
            $height = $d['total'] ? max(3, (int)round($d['total'] / $peak * 100)) : 0;
            $qr_share = $d['total'] ? (int)round($d['qr'] / $d['total'] * 100) : 0;
            $label = sprintf('%s: %d click%s (%d QR)',
                mysql2date('D j M', $day . ' 00:00:00'), $d['total'], $d['total'] === 1 ? '' : 's', $d['qr']);
        ?>
          <div title="<?php echo esc_attr($label); ?>">
            <div class="slwp-bar" style="height:<?php echo (int)$height; ?>%"><i style="height:<?php echo (int)$qr_share; ?>%"></i></div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="slwp-axis">
        <span><?php echo esc_html($now->modify('-29 days')->format('j M')); ?></span>
        <span>today</span>
      </div>

      <div class="slwp-cols" style="margin-top:2em">
        <div>
          <h2>Top browsers</h2>
          <table class="wp-list-table widefat fixed striped">
            <?php if (!$browsers) : ?>
              <tr><td>No clicks recorded yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($browsers as $b) : ?>
              <tr>
                <td><?php echo $b->browser === '' ? '<em>unknown</em>' : esc_html($b->browser); ?></td>
                <td style="width:5em; text-align:right"><?php echo number_format_i18n((int)$b->c); ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
        </div>

        <div>
          <h2>Top referrers</h2>
          <table class="wp-list-table widefat fixed striped">
            <?php if (!$referrers) : ?>
              <tr><td>No clicks recorded yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($referrers as $r) : ?>
              <tr>
                <td class="slwp-trunc"><?php echo $r->referer === '' ? '<em>direct / unknown</em>' : esc_html($r->referer); ?></td>
                <td style="width:5em; text-align:right"><?php echo number_format_i18n((int)$r->c); ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
        </div>
      </div>

      <h2 style="margin-top:2em">Recent clicks</h2>
      <?php if (!$recent) : ?>
        <p>Nothing yet.</p>
      <?php else : ?>
        <table class="wp-list-table widefat fixed striped">
          <thead>
            <tr>
              <th style="width:12em">When</th>
              <th style="width:5em">Source</th>
              <th style="width:11em">Visitor</th>
              <th style="width:10em">Browser</th>
              <th>Referrer</th>
              <th>User agent</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($recent as $c) : ?>
            <tr class="<?php echo $c->is_bot ? 'slwp-dim' : ''; ?>">
              <td><?php echo esc_html(mysql2date('M j, Y g:ia', $c->clicked_at)); ?></td>
              <td><?php echo $c->source === 'qr' ? '<span class="slwp-badge">QR</span>' : 'web'; ?></td>
              <td>
                <?php echo $c->ip_display ? esc_html($c->ip_display) : '<em>hidden</em>'; ?>
                <?php echo $c->is_bot ? '<em>(bot)</em>' : ''; ?>
              </td>
              <td><?php echo $c->browser ? esc_html($c->browser) : '&mdash;'; ?></td>
              <td class="slwp-trunc"><?php echo $c->referer ? esc_html($c->referer) : '&mdash;'; ?></td>
              <td class="slwp-trunc"><?php echo $c->user_agent ? esc_html($c->user_agent) : '&mdash;'; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h2 style="margin-top:2em">Housekeeping</h2>
      <p class="description">
        First click: <?php echo $summary->first_click ? esc_html(mysql2date('M j, Y g:ia', $summary->first_click)) : 'never'; ?><br>
        Created: <?php echo esc_html(mysql2date('M j, Y g:ia', $link->created_at)); ?>
      </p>
      <form method="post" onsubmit="return confirm('Erase all recorded clicks for this link? The link itself is kept.');">
        <?php wp_nonce_field('slwp_clear_' . $id); ?>
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
        <?php submit_button('Clear click history', 'delete', 'slwp_clear', false); ?>
      </form>
    </div>
    <?php
}
