<?php
/**
 * The printable QR page served at /slug?qr, and the SVG download behind
 * /slug?qr&dl=1.
 *
 * This page is deliberately standalone rather than themed: it exists to be
 * printed or handed to someone, and a theme's header, nav and footer are only
 * in the way. Everything it needs is inline, so it renders with no enqueued
 * assets and no extra requests.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Render the QR page for a link, or serve the download. Never returns.
 *
 * @param object $link Row from the links table.
 */
function slwp_render_qr_page($link)
{
    // The encoder is a few hundred lines of lookup tables that nothing else
    // needs, so it loads only here. The guard lets this plugin coexist with
    // the standalone version of the tool, which ships the same file.
    if (!function_exists('sl_qr_svg')) {
        require_once SLWP_DIR . 'includes/qr.php';
    }

    $slug      = $link->slug;
    $short_url = slwp_short_url($slug);
    $target    = slwp_qr_target_url($slug);
    $ecc       = slwp_opt('qr_ecc');

    // Downloaded artwork is vector, so a fixed module size is fine -- it
    // scales to any physical size without losing crispness.
    if (isset($_GET['dl'])) {
        $svg = sl_qr_svg($target, $ecc, 8, 4);
        if ($svg === null) {
            wp_die('This link is too long to encode as a QR code.', 'QR code failed', ['response' => 500]);
        }

        $name = preg_replace('/[^A-Za-z0-9._-]/', '', $slug);
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="qr-' . $name . '.svg"');
        echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput -- generated markup
        exit;
    }

    $svg = sl_qr_svg($target, $ecc, (int)slwp_opt('qr_module_size'), 4);
    if ($svg === null) {
        wp_die('This link is too long to encode as a QR code.', 'QR code failed', ['response' => 500]);
    }

    status_header(200);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    ?><!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>QR code for <?php echo esc_html($short_url); ?></title>
<style>
  :root { --bg:#f6f8fa; --panel:#fff; --ink:#1f2328; --muted:#57606a; --line:#d0d7de; --accent:#1f6feb; }
  @media (prefers-color-scheme: dark) {
    :root { --bg:#0d1117; --panel:#161b22; --ink:#e6edf3; --muted:#9198a1; --line:#30363d; --accent:#4493f8; }
  }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--ink);
         font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
  main { max-width:30rem; margin:6vh auto; padding:0 1.25rem; text-align:center; }
  .card { background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:1.75rem; }
  .qr { display:inline-block; line-height:0; background:#fff; padding:12px; border-radius:8px; }
  .qr svg { max-width:100%; height:auto; }
  h1 { font-size:1.05rem; margin:0 0 .25rem; font-weight:600; word-break:break-all; }
  .title { color:var(--muted); font-size:.9rem; margin:0 0 1.25rem; }
  .dest { color:var(--muted); font-size:.82rem; margin:1rem 0 0; word-break:break-all; }
  .actions { margin-top:1.25rem; display:flex; gap:.5rem; justify-content:center; flex-wrap:wrap; }
  .btn { padding:.5rem .9rem; font:inherit; font-size:.9rem; text-decoration:none; cursor:pointer;
         color:var(--ink); background:var(--panel); border:1px solid var(--line); border-radius:7px; }
  .btn:hover { border-color:var(--accent); }
  .btn--primary { background:var(--accent); color:#fff; border-color:var(--accent); }
  @media print {
    body { background:#fff; }
    .card { border:0; padding:0; }
    .actions, .dest, .title { display:none; }
  }
</style>
<main>
  <div class="card">
    <div class="qr"><?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput -- generated markup ?></div>
    <h1><?php echo esc_html($short_url); ?></h1>
    <?php if (!empty($link->title)) : ?>
      <p class="title"><?php echo esc_html($link->title); ?></p>
    <?php endif; ?>
    <div class="actions">
      <a class="btn btn--primary" href="?qr&amp;dl=1">Download SVG</a>
      <button class="btn" type="button" onclick="window.print()">Print</button>
      <button class="btn" id="copy" type="button">Copy link</button>
    </div>
    <p class="dest">Scans of this code are tracked separately from ordinary clicks.</p>
  </div>
</main>
<script>
document.getElementById('copy').addEventListener('click', function () {
  var b = this, url = <?php echo wp_json_encode($short_url); ?>;
  var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy link'; }, 1200); };
  if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(url).then(done); }
  else {
    var ta = document.createElement('textarea');
    ta.value = url; document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); done(); } catch (e) {}
    document.body.removeChild(ta);
  }
});
</script>
</html><?php
    exit;
}
