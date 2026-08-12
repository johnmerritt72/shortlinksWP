<?php
/**
 * Admin screens: the link list and the add/edit form.
 *
 * Authentication, capabilities and CSRF are all WordPress's job here -- the
 * standalone version's login, session handling, bcrypt hashing, lockout and
 * token code has no equivalent in this file on purpose.
 *
 * The per-link statistics screen lives in stats.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once SLWP_DIR . 'includes/stats.php';

const SLWP_CAP = 'manage_options';

add_action('admin_menu', 'slwp_admin_menu');

function slwp_admin_menu()
{
    $hook = add_menu_page(
        'Short Links',
        'Short Links',
        SLWP_CAP,
        'slwp',
        'slwp_admin_page',
        'dashicons-admin-links',
        30
    );

    // Actions run on load, before any output, so they can redirect afterwards
    // and leave a clean URL that survives a refresh without resubmitting.
    add_action('load-' . $hook, 'slwp_handle_actions');
}

/* -------------------------------------------------------------------------
 * Actions
 * ---------------------------------------------------------------------- */

function slwp_handle_actions()
{
    if (!current_user_can(SLWP_CAP)) {
        return;
    }

    if (isset($_POST['slwp_save'])) {
        check_admin_referer('slwp_save_link');
        slwp_save_link();
    }

    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

    if (isset($_POST['slwp_clear']) && $id) {
        check_admin_referer('slwp_clear_' . $id);
        slwp_clear_clicks($id);
        slwp_redirect_back('cleared', ['view' => 'stats', 'id' => $id]);
    }

    $action = isset($_GET['slwp_action']) ? sanitize_key($_GET['slwp_action']) : '';

    // Runs here rather than in the render callback because it streams a file
    // and has to get in before WordPress has sent any admin markup.
    if ($action === 'export' && $id) {
        check_admin_referer('slwp_export_' . $id);
        slwp_export_csv($id);
    }

    if ($action === 'delete' && $id) {
        check_admin_referer('slwp_delete_' . $id);
        slwp_delete_link($id);
        slwp_redirect_back('deleted');
    }

    if ($action === 'toggle' && $id) {
        check_admin_referer('slwp_toggle_' . $id);
        slwp_toggle_link($id);
        slwp_redirect_back('toggled');
    }
}

function slwp_save_link()
{
    global $wpdb;

    $id          = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $slug        = isset($_POST['slug']) ? trim(sanitize_text_field(wp_unslash($_POST['slug']))) : '';
    $destination = isset($_POST['destination']) ? trim(wp_unslash($_POST['destination'])) : '';
    $title       = isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : '';
    $notes       = isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash($_POST['notes'])) : '';
    $expires     = isset($_POST['expires_at']) ? sanitize_text_field(wp_unslash($_POST['expires_at'])) : '';
    $redirect    = isset($_POST['redirect_type']) && (int)$_POST['redirect_type'] === 301 ? 301 : 302;
    $is_active   = empty($_POST['is_active']) ? 0 : 1;

    $errors = [];

    if ($slug === '') {
        $slug = slwp_unique_slug();
    }

    if (!slwp_slug_is_valid($slug)) {
        $errors[] = 'Slugs can use letters, numbers, dot, dash, underscore and tilde, up to 180 characters.';
    } else {
        $table = slwp_table('links');
        $taken = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE slug = %s AND id <> %d", $slug, $id
        ));
        if ($taken) {
            $errors[] = sprintf('The slug "%s" is already in use.', $slug);
        }

        $conflict = slwp_wp_conflict($slug);
        if ($conflict !== '') {
            $errors[] = $conflict . ' Short links only resolve where WordPress has nothing, so this one would never fire.';
        }
    }

    list($destination, $url_error) = slwp_normalize_url($destination);
    if ($url_error !== '') {
        $errors[] = $url_error;
    }

    // Stored as the wall-clock time in the site's timezone, matching
    // current_time('mysql'), so the resolver can compare the two as strings.
    // WordPress pins PHP's default timezone to UTC, so strtotime() reads the
    // typed value literally rather than shifting it.
    $expires_at = null;
    if ($expires !== '') {
        $ts = strtotime($expires);
        if (!$ts) {
            $errors[] = 'That expiry date could not be read.';
        } else {
            $expires_at = gmdate('Y-m-d H:i:s', $ts);
        }
    }

    if ($errors) {
        set_transient('slwp_form_' . get_current_user_id(), [
            'errors' => $errors,
            'values' => compact('id', 'slug', 'destination', 'title', 'notes', 'expires', 'redirect', 'is_active'),
        ], 60);

        slwp_redirect_back('', $id ? ['view' => 'edit', 'id' => $id] : ['view' => 'new']);
    }

    $now  = current_time('mysql');
    $data = [
        'slug'          => $slug,
        'destination'   => $destination,
        'title'         => $title !== '' ? $title : null,
        'notes'         => $notes !== '' ? $notes : null,
        'expires_at'    => $expires_at,
        'redirect_type' => $redirect,
        'is_active'     => $is_active,
        'updated_at'    => $now,
    ];

    if ($id) {
        $wpdb->update(slwp_table('links'), $data, ['id' => $id]);
    } else {
        $data['created_at'] = $now;
        $wpdb->insert(slwp_table('links'), $data);
    }

    // A cached 404 from before this link existed would outlive its creation,
    // and PHP would never run to notice.
    slwp_purge_caches();

    slwp_redirect_back($id ? 'updated' : 'created');
}

function slwp_delete_link($id)
{
    global $wpdb;

    // No FOREIGN KEY on the clicks table (dbDelta cannot manage constraints),
    // so the cascade happens here.
    $wpdb->delete(slwp_table('clicks'), ['link_id' => $id], ['%d']);
    $wpdb->delete(slwp_table('links'), ['id' => $id], ['%d']);

    slwp_purge_caches();
}

function slwp_toggle_link($id)
{
    global $wpdb;
    $table = slwp_table('links');

    $wpdb->query($wpdb->prepare(
        "UPDATE $table SET is_active = 1 - is_active, updated_at = %s WHERE id = %d",
        current_time('mysql'), $id
    ));

    slwp_purge_caches();
}

/** Back to the list (or wherever $args points) with a status message. */
function slwp_redirect_back($message = '', $args = [])
{
    $url = add_query_arg(array_merge(['page' => 'slwp'], $args), admin_url('admin.php'));
    if ($message !== '') {
        $url = add_query_arg('slwp_msg', $message, $url);
    }

    wp_safe_redirect($url);
    exit;
}

/* -------------------------------------------------------------------------
 * Screens
 * ---------------------------------------------------------------------- */

function slwp_admin_page()
{
    if (!current_user_can(SLWP_CAP)) {
        wp_die('You do not have permission to manage short links.');
    }

    $view = isset($_GET['view']) ? sanitize_key($_GET['view']) : 'list';

    if ($view === 'new' || $view === 'edit') {
        slwp_render_form();
        return;
    }

    if ($view === 'stats') {
        slwp_render_stats();
        return;
    }

    slwp_render_list();
}

function slwp_render_notices()
{
    $messages = [
        'created' => 'Short link created.',
        'updated' => 'Short link updated.',
        'deleted' => 'Short link deleted.',
        'toggled' => 'Short link status changed.',
        'cleared' => 'Click history erased.',
    ];

    $msg = isset($_GET['slwp_msg']) ? sanitize_key($_GET['slwp_msg']) : '';
    if (isset($messages[$msg])) {
        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            esc_html($messages[$msg]));
    }
}

/** Pull back the errors and input from a failed save, then clear them. */
function slwp_take_form_state()
{
    $key   = 'slwp_form_' . get_current_user_id();
    $state = get_transient($key);
    delete_transient($key);

    return is_array($state) ? $state : ['errors' => [], 'values' => []];
}

function slwp_render_list()
{
    global $wpdb;

    $table = slwp_table('links');
    $links = $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC");
    $new   = add_query_arg(['page' => 'slwp', 'view' => 'new'], admin_url('admin.php'));
    ?>
    <div class="wrap">
      <h1 class="wp-heading-inline">Short Links</h1>
      <a href="<?php echo esc_url($new); ?>" class="page-title-action">Add New</a>
      <hr class="wp-header-end">

      <?php slwp_render_notices(); ?>

      <table class="wp-list-table widefat fixed striped">
        <thead>
          <tr>
            <th scope="col">Short link</th>
            <th scope="col">Destination</th>
            <th scope="col" style="width:7em">Clicks</th>
            <th scope="col" style="width:12em">Last click</th>
            <th scope="col" style="width:7em">Status</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$links) : ?>
          <tr><td colspan="5">No short links yet. <a href="<?php echo esc_url($new); ?>">Create the first one.</a></td></tr>
        <?php endif; ?>

        <?php foreach ($links as $link) :
            $short  = slwp_short_url($link->slug);
            $edit   = add_query_arg(['page' => 'slwp', 'view' => 'edit', 'id' => $link->id], admin_url('admin.php'));
            $stats  = add_query_arg(['page' => 'slwp', 'view' => 'stats', 'id' => $link->id], admin_url('admin.php'));
            $toggle = wp_nonce_url(add_query_arg(['page' => 'slwp', 'slwp_action' => 'toggle', 'id' => $link->id], admin_url('admin.php')), 'slwp_toggle_' . $link->id);
            $delete = wp_nonce_url(add_query_arg(['page' => 'slwp', 'slwp_action' => 'delete', 'id' => $link->id], admin_url('admin.php')), 'slwp_delete_' . $link->id);
            $expired = !empty($link->expires_at) && $link->expires_at <= current_time('mysql');
        ?>
          <tr>
            <td>
              <strong><a href="<?php echo esc_url($stats); ?>">/<?php echo esc_html($link->slug); ?></a></strong>
              <?php if ($link->title) : ?>
                <br><span class="description"><?php echo esc_html($link->title); ?></span>
              <?php endif; ?>
              <div class="row-actions">
                <span><a href="<?php echo esc_url($stats); ?>">Stats</a> | </span>
                <span><a href="<?php echo esc_url($edit); ?>">Edit</a> | </span>
                <span><a href="<?php echo esc_url($short . '?qr'); ?>" target="_blank" rel="noopener">QR code</a> | </span>
                <span><a href="<?php echo esc_url($short); ?>" target="_blank" rel="noopener">Visit</a> | </span>
                <span><a href="<?php echo esc_url($toggle); ?>"><?php echo $link->is_active ? 'Disable' : 'Enable'; ?></a> | </span>
                <span class="trash"><a href="<?php echo esc_url($delete); ?>"
                   onclick="return confirm('Delete this short link and all of its click history?');">Delete</a></span>
              </div>
            </td>
            <td class="column-primary"><a href="<?php echo esc_url($link->destination); ?>" target="_blank" rel="noopener nofollow"><?php echo esc_html(wp_html_excerpt($link->destination, 70, '…')); ?></a></td>
            <td>
              <a href="<?php echo esc_url($stats); ?>"><?php echo number_format_i18n((int)$link->click_count); ?></a>
              <?php if ($link->qr_count) : ?>
                <span class="description">(<?php echo number_format_i18n((int)$link->qr_count); ?> QR)</span>
              <?php endif; ?>
            </td>
            <td><?php echo $link->last_clicked_at ? esc_html(mysql2date('M j, Y g:ia', $link->last_clicked_at)) : '&mdash;'; ?></td>
            <td>
              <?php if (!$link->is_active) : ?>
                <span style="color:#b32d2e">Disabled</span>
              <?php elseif ($expired) : ?>
                <span style="color:#b32d2e">Expired</span>
              <?php else : ?>
                <span style="color:#00786f">Active</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

function slwp_render_form()
{
    global $wpdb;

    $state  = slwp_take_form_state();
    $errors = $state['errors'];
    $v      = $state['values'];

    $id   = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $link = null;

    if ($id) {
        $table = slwp_table('links');
        $link  = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
        if (!$link) {
            wp_die('That short link no longer exists.');
        }
    }

    // Rejected input wins over the stored row, so a failed save does not throw
    // away what was typed.
    $slug        = isset($v['slug']) ? $v['slug'] : ($link ? $link->slug : '');
    $destination = isset($v['destination']) ? $v['destination'] : ($link ? $link->destination : '');
    $title       = isset($v['title']) ? $v['title'] : ($link ? $link->title : '');
    $notes       = isset($v['notes']) ? $v['notes'] : ($link ? $link->notes : '');
    $redirect    = isset($v['redirect']) ? $v['redirect'] : ($link ? (int)$link->redirect_type : 302);
    $is_active   = isset($v['is_active']) ? $v['is_active'] : ($link ? (int)$link->is_active : 1);
    $expires     = isset($v['expires']) ? $v['expires']
        : ($link && $link->expires_at ? mysql2date('Y-m-d\TH:i', $link->expires_at) : '');

    $home = trailingslashit(home_url());
    ?>
    <div class="wrap">
      <h1><?php echo $link ? 'Edit short link' : 'Add short link'; ?></h1>

      <?php if ($errors) : ?>
        <div class="notice notice-error">
          <?php foreach ($errors as $error) : ?>
            <p><?php echo esc_html($error); ?></p>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <form method="post" action="<?php echo esc_url(add_query_arg(['page' => 'slwp'], admin_url('admin.php'))); ?>">
        <?php wp_nonce_field('slwp_save_link'); ?>
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="slwp-slug">Short link</label></th>
            <td>
              <span style="color:#646970"><?php echo esc_html($home); ?></span><input
                 name="slug" id="slwp-slug" type="text" class="regular-text" value="<?php echo esc_attr($slug); ?>"
                 placeholder="leave blank for a random one">
              <p class="description">
                Resolved only when WordPress has no post, page or archive at this path, so your
                own content always wins. A clash is refused when you save.
              </p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="slwp-destination">Destination</label></th>
            <td>
              <input name="destination" id="slwp-destination" type="text" class="large-text"
                     value="<?php echo esc_attr($destination); ?>" placeholder="https://example.com/page" required>
              <p class="description">http:// and https:// only. A bare domain gets https:// added.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="slwp-title">Label</label></th>
            <td>
              <input name="title" id="slwp-title" type="text" class="regular-text" value="<?php echo esc_attr($title); ?>">
              <p class="description">For your own reference, and shown on the printable QR page.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="slwp-redirect">Redirect type</label></th>
            <td>
              <select name="redirect_type" id="slwp-redirect">
                <option value="302" <?php selected($redirect, 302); ?>>302 temporary (recommended)</option>
                <option value="301" <?php selected($redirect, 301); ?>>301 permanent</option>
              </select>
              <p class="description">
                Stick with 302 unless you need the SEO link equity: browsers cache a 301 hard
                enough that repeat visits stop reaching the tracker, and later edits to the
                destination may never take effect for people who already followed the link.
              </p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="slwp-expires">Expires</label></th>
            <td>
              <input name="expires_at" id="slwp-expires" type="datetime-local" value="<?php echo esc_attr($expires); ?>">
              <p class="description">Optional. After this the link stops resolving and the URL 404s normally.</p>
            </td>
          </tr>
          <tr>
            <th scope="row">Status</th>
            <td>
              <label><input type="checkbox" name="is_active" value="1" <?php checked($is_active, 1); ?>> Active</label>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="slwp-notes">Notes</label></th>
            <td><textarea name="notes" id="slwp-notes" class="large-text" rows="3"><?php echo esc_textarea($notes); ?></textarea></td>
          </tr>
        </table>

        <?php submit_button($link ? 'Save changes' : 'Create short link', 'primary', 'slwp_save'); ?>
      </form>
    </div>
    <?php
}
