<?php
/**
 * Plugin Name: BookPoint License Server
 * Description: License validation + update server for BookPoint plugin.
 * Version: 1.0.0
 */

defined('ABSPATH') || exit;

final class BPLS_Server {

  const CPT = 'bpls_license';
  const OPT_SECRET = 'bpls_secret';
  const OPT_LATEST_VERSION = 'bpls_latest_version';
  const OPT_DOWNLOAD_BASE = 'bpls_download_base'; // where ZIP is hosted (optional)
  const COOKIE_NAME = 'bpls_portal_session';

  public static function init(): void {
    add_action('init', [__CLASS__, 'register_cpt']);
    add_action('admin_menu', [__CLASS__, 'admin_menu']);
    add_action('admin_init', [__CLASS__, 'register_settings']);

    register_activation_hook(__FILE__, [__CLASS__, 'activate']);

    add_action('rest_api_init', [__CLASS__, 'register_routes']);

    // Protected download endpoint
    add_action('init', [__CLASS__, 'maybe_serve_download']);

    add_action('admin_post_bpls_revoke_site', [__CLASS__, 'handle_revoke_site']);

    add_action('admin_post_bpls_bulk_generate', [__CLASS__, 'handle_bulk_generate']);

    add_shortcode('bpls_portal', [__CLASS__, 'shortcode_portal']);
    add_action('admin_post_nopriv_bpls_portal_send_link', [__CLASS__, 'portal_send_link']);
    add_action('admin_post_bpls_portal_send_link', [__CLASS__, 'portal_send_link']);
    add_action('admin_post_nopriv_bpls_portal_revoke', [__CLASS__, 'portal_revoke']);
    add_action('admin_post_bpls_portal_revoke', [__CLASS__, 'portal_revoke']);

    add_action('admin_post_nopriv_bpls_portal_logout', [__CLASS__, 'portal_logout_handler']);
    add_action('admin_post_bpls_portal_logout', [__CLASS__, 'portal_logout_handler']);

    add_action('admin_post_nopriv_bpls_portal_download', [__CLASS__, 'portal_download_plan']);
    add_action('admin_post_bpls_portal_download', [__CLASS__, 'portal_download_plan']);

    add_action('admin_post_nopriv_bpls_portal_change_email_request', [__CLASS__, 'portal_change_email_request']);
    add_action('admin_post_bpls_portal_change_email_request', [__CLASS__, 'portal_change_email_request']);
    add_action('admin_post_nopriv_bpls_portal_change_email_confirm', [__CLASS__, 'portal_change_email_confirm']);
    add_action('admin_post_bpls_portal_change_email_confirm', [__CLASS__, 'portal_change_email_confirm']);

    // License meta box + save
    add_action('add_meta_boxes', function(){
      add_meta_box('bpls_license_meta', 'License Details', function($post){
        $key = get_post_meta($post->ID, 'license_key', true);
        $expires = get_post_meta($post->ID, 'expires_at', true);
        $status = get_post_meta($post->ID, 'status', true) ?: 'active';
        $max_sites = (int)get_post_meta($post->ID, 'max_sites', true);
        $allowed = get_post_meta($post->ID, 'allowed_sites', true);
        $bound = get_post_meta($post->ID, 'bound_sites', true);
        if (!is_array($bound)) $bound = [];

        $products = get_post_meta($post->ID, 'product_ids', true);
        if (!is_array($products)) $products = [];

        $max_seats = (int)get_post_meta($post->ID, 'max_seats', true);
        $customer_email = (string)get_post_meta($post->ID, 'customer_email', true);
        $plan_name = (string)get_post_meta($post->ID, 'plan_name', true);
        wp_nonce_field('bpls_save_license_meta', 'bpls_nonce');
        ?>
        <p><label><strong>License Key</strong></label><br>
          <input type="text" name="bpls_license_key" value="<?php echo esc_attr($key); ?>" style="width:420px;">
          <button type="button" class="button" onclick="document.querySelector('[name=bpls_license_key]').value='<?php echo esc_js(wp_generate_password(32,false,false)); ?>'.toUpperCase();">Generate</button>
        </p>

        <p><label><strong>Status</strong></label><br>
          <select name="bpls_status">
            <option value="active" <?php selected($status,'active'); ?>>active</option>
            <option value="disabled" <?php selected($status,'disabled'); ?>>disabled</option>
          </select>
        </p>

        <p><label><strong>Expires At</strong></label><br>
          <input type="date" name="bpls_expires_at" value="<?php echo esc_attr($expires); ?>">
        </p>

        <p><label><strong>Max Sites (optional)</strong></label><br>
          <input type="number" name="bpls_max_sites" value="<?php echo esc_attr((string)$max_sites); ?>" min="0" max="999">
        </p>

        <p><label><strong>Product IDs</strong> (one per line)</label><br>
          <textarea name="bpls_product_ids" style="width:520px;height:90px;"><?php echo esc_textarea(implode("\n", $products)); ?></textarea>
          <br><span class="description">Example: bookpoint&#10;bp-addon-ics</span>
        </p>

        <p><label><strong>Max Seats</strong> (site/device limit)</label><br>
          <input type="number" name="bpls_max_seats" value="<?php echo esc_attr((string)$max_seats); ?>" min="1" max="999">
        </p>

        <p><label><strong>Plan Name</strong></label><br>
          <input type="text" name="bpls_plan_name" value="<?php echo esc_attr($plan_name); ?>" style="width:320px;">
        </p>

        <p><label><strong>Customer Email</strong></label><br>
          <input type="email" name="bpls_customer_email" value="<?php echo esc_attr($customer_email); ?>" style="width:320px;">
        </p>

        <p><label><strong>Allowed Sites (optional, one per line, host only)</strong></label><br>
          <textarea name="bpls_allowed_sites" style="width:520px;height:90px;"><?php echo esc_textarea((string)$allowed); ?></textarea>
          <br><span class="description">Example: example.com (not https://example.com)</span>
        </p>

        <p><label><strong>Bound Sites (auto)</strong></label><br>
        <?php
          if (!is_array($bound)) $bound = [];
          echo '<ul>';
          foreach ($bound as $seat) {
            $site = esc_html($seat['site'] ?? '');
            $fs = esc_html($seat['first_seen'] ?? '');
            $ls = esc_html($seat['last_seen'] ?? '');

            $url = wp_nonce_url(
              admin_url('admin-post.php?action=bpls_revoke_site&license_id='.(int)$post->ID.'&site='.rawurlencode((string)($seat['site'] ?? ''))),
              'bpls_revoke_site'
            );

            echo "<li><code>{$site}</code> <small>first: {$fs} | last: {$ls}</small> ";
            echo '<a class="button button-small" href="'.esc_url($url).'" onclick="return confirm(\'Revoke this site seat?\');">Revoke</a>';
            echo "</li>";
          }
          echo '</ul>';
        ?>
        </p>
        <?php
      }, BPLS_Server::CPT, 'normal', 'high');
    });

    add_action('save_post_' . BPLS_Server::CPT, function($post_id){
      if (!isset($_POST['bpls_nonce']) || !wp_verify_nonce($_POST['bpls_nonce'], 'bpls_save_license_meta')) return;
      if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
      if (!current_user_can('manage_options')) return;

      update_post_meta($post_id, 'license_key', sanitize_text_field($_POST['bpls_license_key'] ?? ''));
      update_post_meta($post_id, 'status', sanitize_text_field($_POST['bpls_status'] ?? 'active'));
      update_post_meta($post_id, 'expires_at', sanitize_text_field($_POST['bpls_expires_at'] ?? ''));
      update_post_meta($post_id, 'max_sites', (int)($_POST['bpls_max_sites'] ?? 0));
      update_post_meta($post_id, 'allowed_sites', sanitize_textarea_field($_POST['bpls_allowed_sites'] ?? ''));

      $product_ids_raw = (string)($_POST['bpls_product_ids'] ?? '');
      $product_ids = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $product_ids_raw)))));
      update_post_meta($post_id, 'product_ids', $product_ids);

      update_post_meta($post_id, 'max_seats', (int)($_POST['bpls_max_seats'] ?? 1));
      update_post_meta($post_id, 'plan_name', sanitize_text_field($_POST['bpls_plan_name'] ?? ''));
      update_post_meta($post_id, 'customer_email', sanitize_email($_POST['bpls_customer_email'] ?? ''));
    });
  }

  public static function register_cpt(): void {
    register_post_type(self::CPT, [
      'label' => 'Licenses',
      'public' => false,
      'show_ui' => true,
      'menu_icon' => 'dashicons-admin-network',
      'supports' => ['title'],
    ]);
  }

  public static function admin_menu(): void {
    add_submenu_page(
      'edit.php?post_type=' . self::CPT,
      'Settings',
      'Settings',
      'manage_options',
      'bpls_settings',
      [__CLASS__, 'render_settings_page']
    );

    add_submenu_page(
      'edit.php?post_type=' . self::CPT,
      'Audit Logs',
      'Audit Logs',
      'manage_options',
      'bpls_audit',
      [__CLASS__, 'render_audit_page']
    );

    add_submenu_page(
      'edit.php?post_type=' . self::CPT,
      'Bulk Generator',
      'Bulk Generator',
      'manage_options',
      'bpls_bulk',
      [__CLASS__, 'render_bulk_page']
    );
  }

  public static function register_settings(): void {
    register_setting('bpls_settings', self::OPT_SECRET);
    register_setting('bpls_settings', self::OPT_LATEST_VERSION);
    register_setting('bpls_settings', self::OPT_DOWNLOAD_BASE);
  }

  public static function render_settings_page(): void {
    if (!current_user_can('manage_options')) return;

    $secret = (string)get_option(self::OPT_SECRET, '');
    if ($secret === '') {
      $secret = wp_generate_password(48, true, true);
      update_option(self::OPT_SECRET, $secret, false);
    }

    ?>
    <div class="wrap">
      <h1>BookPoint License Server Settings</h1>

      <form method="post" action="options.php">
        <?php settings_fields('bpls_settings'); ?>

        <table class="form-table">
          <tr>
            <th>Signing Secret</th>
            <td>
              <input type="text" name="<?php echo esc_attr(self::OPT_SECRET); ?>" value="<?php echo esc_attr($secret); ?>" class="regular-text" style="width:520px;">
              <p class="description">Used to sign download links and validate requests. Keep it private.</p>
            </td>
          </tr>

          <tr>
            <th>Latest Version</th>
            <td>
              <input type="text" name="<?php echo esc_attr(self::OPT_LATEST_VERSION); ?>" value="<?php echo esc_attr((string)get_option(self::OPT_LATEST_VERSION, '5.0.0')); ?>" class="regular-text">
              <p class="description">Example: 5.1.0</p>
            </td>
          </tr>

          <tr>
            <th>Download Base URL (optional)</th>
            <td>
              <input type="text" name="<?php echo esc_attr(self::OPT_DOWNLOAD_BASE); ?>" value="<?php echo esc_attr((string)get_option(self::OPT_DOWNLOAD_BASE, '')); ?>" class="regular-text" style="width:520px;">
              <p class="description">If you host ZIP in a static URL/CDN, put base URL here. Otherwise we’ll serve ZIP through this server endpoint.</p>
            </td>
          </tr>
        </table>

        <?php submit_button('Save'); ?>
      </form>

      <hr>
      <h2>How to use</h2>
      <p>Validate endpoint: <code>/wp-json/bookpoint/v1/validate</code></p>
      <p>Updates endpoint: <code>/wp-json/bookpoint/v1/updates</code></p>
      <p>Protected download endpoint: <code>/?bpls_download=1&amp;file=bookpoint.zip&amp;exp=...&amp;sig=...</code></p>

    </div>
    <?php
  }

  public static function register_routes(): void {
    register_rest_route('bookpoint/v1', '/validate', [
      'methods' => 'POST',
      'callback' => [__CLASS__, 'api_validate'],
      'permission_callback' => '__return_true',
    ]);

    register_rest_route('bookpoint/v1', '/updates', [
      'methods' => 'GET',
      'callback' => [__CLASS__, 'api_updates'],
      'permission_callback' => '__return_true',
    ]);
  }

  public static function activate(): void {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table = $wpdb->prefix . 'bpls_audit';
    $charset = $wpdb->get_charset_collate();

    dbDelta("
      CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        created_at DATETIME NOT NULL,
        license_key_hash CHAR(64) NOT NULL,
        product_id VARCHAR(80) NULL,
        site VARCHAR(190) NULL,
        ip VARCHAR(60) NULL,
        user_agent VARCHAR(255) NULL,
        result VARCHAR(30) NOT NULL,
        message VARCHAR(190) NULL,
        PRIMARY KEY (id),
        KEY created_at (created_at),
        KEY license_key_hash (license_key_hash),
        KEY product_id (product_id),
        KEY site (site),
        KEY result (result)
      ) {$charset};
    ");

    $table = $wpdb->prefix . 'bpls_portal_tokens';
    dbDelta("
      CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        email VARCHAR(190) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        used TINYINT(1) NOT NULL DEFAULT 0,
        ip VARCHAR(60) NULL,
        PRIMARY KEY (id),
        KEY email (email),
        KEY token_hash (token_hash),
        KEY expires_at (expires_at)
      ) {$charset};
    ");

    $table = $wpdb->prefix . 'bpls_portal_sessions';
    dbDelta("
      CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        email VARCHAR(190) NOT NULL,
        session_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        ip VARCHAR(60) NULL,
        user_agent VARCHAR(255) NULL,
        PRIMARY KEY (id),
        KEY email (email),
        KEY session_hash (session_hash),
        KEY expires_at (expires_at)
      ) {$charset};
    ");

    $table = $wpdb->prefix . 'bpls_email_changes';
    dbDelta("
      CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        old_email VARCHAR(190) NOT NULL,
        new_email VARCHAR(190) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        license_ids TEXT NOT NULL,
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        used TINYINT(1) NOT NULL DEFAULT 0,
        ip VARCHAR(60) NULL,
        PRIMARY KEY (id),
        KEY token_hash (token_hash),
        KEY old_email (old_email),
        KEY new_email (new_email),
        KEY expires_at (expires_at)
      ) {$charset};
    ");
  }

  private static function audit(string $license_key, string $product_id, string $site, string $result, string $message=''): void {
    global $wpdb;
    $table = $wpdb->prefix . 'bpls_audit';

    $wpdb->insert($table, [
      'created_at' => current_time('mysql'),
      'license_key_hash' => hash('sha256', $license_key),
      'product_id' => $product_id ?: null,
      'site' => $site ?: null,
      'ip' => ($_SERVER['REMOTE_ADDR'] ?? ''),
      'user_agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
      'result' => $result,
      'message' => substr($message, 0, 190),
    ], ['%s','%s','%s','%s','%s','%s','%s','%s','%s']);
  }

  private static function get_bound_sites(int $license_post_id): array {
    $bound = get_post_meta($license_post_id, 'bound_sites', true);
    if (!is_array($bound)) $bound = [];
    $out = [];
    foreach ($bound as $item) {
      if (!is_array($item)) continue;
      $site = strtolower(trim((string)($item['site'] ?? '')));
      if ($site === '') continue;
      $out[] = [
        'site' => $site,
        'first_seen' => (string)($item['first_seen'] ?? ''),
        'last_seen' => (string)($item['last_seen'] ?? ''),
      ];
    }
    return $out;
  }

  private static function save_bound_sites(int $license_post_id, array $bound): void {
    update_post_meta($license_post_id, 'bound_sites', array_values($bound));
  }

  private static function touch_or_bind_site(int $license_post_id, string $site_norm): array {
    $max = (int)get_post_meta($license_post_id, 'max_seats', true);
    if ($max <= 0) $max = 1;

    $bound = self::get_bound_sites($license_post_id);
    $now = current_time('mysql');

    foreach ($bound as &$seat) {
      if ($seat['site'] === $site_norm) {
        $seat['last_seen'] = $now;
        self::save_bound_sites($license_post_id, $bound);
        return ['ok'=>true,'message'=>'OK'];
      }
    }
    unset($seat);

    if (count($bound) >= $max) {
      return ['ok'=>false,'message'=>'Seat limit reached'];
    }

    $bound[] = ['site'=>$site_norm,'first_seen'=>$now,'last_seen'=>$now];
    self::save_bound_sites($license_post_id, $bound);

    return ['ok'=>true,'message'=>'OK'];
  }

  private static function license_allows_product(int $license_post_id, string $product_id): bool {
    $products = get_post_meta($license_post_id, 'product_ids', true);
    if (!is_array($products)) $products = [];
    $products = array_map('strval', $products);

    if (empty($products)) return ($product_id === 'bookpoint');
    return in_array($product_id, $products, true);
  }

  public static function handle_revoke_site(): void {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('bpls_revoke_site');

    $license_id = (int)($_GET['license_id'] ?? 0);
    $site = strtolower(trim((string)($_GET['site'] ?? '')));
    if ($license_id <= 0 || $site === '') wp_die('Bad request');

    $bound = self::get_bound_sites($license_id);
    $bound = array_values(array_filter($bound, function($seat) use ($site){
      return ($seat['site'] ?? '') !== $site;
    }));
    self::save_bound_sites($license_id, $bound);

    wp_safe_redirect(admin_url('post.php?post='.$license_id.'&action=edit'));
    exit;
  }

  public static function render_audit_page(): void {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $table = $wpdb->prefix . 'bpls_audit';

    $q = sanitize_text_field($_GET['q'] ?? '');
    $result = sanitize_text_field($_GET['result'] ?? '');
    $product = sanitize_text_field($_GET['product_id'] ?? '');

    $where = "WHERE 1=1";
    $params = [];

    if ($result !== '') { $where .= " AND result = %s"; $params[] = $result; }
    if ($product !== '') { $where .= " AND product_id = %s"; $params[] = $product; }
    if ($q !== '') {
      $where .= " AND (site LIKE %s OR ip LIKE %s OR message LIKE %s)";
      $like = '%' . $wpdb->esc_like($q) . '%';
      $params[] = $like; $params[] = $like; $params[] = $like;
    }

    $sql = "SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT 500";
    $rows = $params ? $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);

    ?>
    <div class="wrap">
      <h1>Audit Logs</h1>
      <form method="get" style="margin:10px 0;">
        <input type="hidden" name="post_type" value="<?php echo esc_attr(self::CPT); ?>">
        <input type="hidden" name="page" value="bpls_audit">
        <input type="text" name="q" value="<?php echo esc_attr($q); ?>" placeholder="search site/ip/message">
        <select name="result">
          <option value="">All results</option>
          <?php foreach (['valid','invalid','expired','unset'] as $r): ?>
            <option value="<?php echo esc_attr($r); ?>" <?php selected($result,$r); ?>><?php echo esc_html($r); ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="product_id" value="<?php echo esc_attr($product); ?>" placeholder="product_id">
        <button class="button">Filter</button>
      </form>

      <table class="widefat striped">
        <thead><tr>
          <th>Time</th><th>Result</th><th>Product</th><th>Site</th><th>IP</th><th>UA</th><th>Message</th>
        </tr></thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr><td colspan="7">No logs</td></tr>
          <?php else: foreach ($rows as $r): ?>
            <tr>
              <td><?php echo esc_html($r['created_at']); ?></td>
              <td><?php echo esc_html($r['result']); ?></td>
              <td><?php echo esc_html($r['product_id']); ?></td>
              <td><code><?php echo esc_html($r['site']); ?></code></td>
              <td><?php echo esc_html($r['ip']); ?></td>
              <td style="max-width:260px;word-break:break-word;"><?php echo esc_html($r['user_agent']); ?></td>
              <td><?php echo esc_html($r['message']); ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php
  }

  public static function render_bulk_page(): void {
    if (!current_user_can('manage_options')) return;

    ?>
    <div class="wrap">
      <h1>Bulk License Generator</h1>
      <p>Create many licenses at once and download CSV.</p>

      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('bpls_bulk_generate'); ?>
        <input type="hidden" name="action" value="bpls_bulk_generate">

        <table class="form-table">
          <tr>
            <th>Count</th>
            <td><input type="number" name="count" value="100" min="1" max="5000"></td>
          </tr>

          <tr>
            <th>Plan Name</th>
            <td><input type="text" name="plan_name" value="Standard" class="regular-text"></td>
          </tr>

          <tr>
            <th>Customer Email (optional)</th>
            <td><input type="email" name="customer_email" value="" class="regular-text"></td>
          </tr>

          <tr>
            <th>Product IDs (one per line)</th>
            <td>
              <textarea name="product_ids" style="width:520px;height:90px;">bookpoint</textarea>
            </td>
          </tr>

          <tr>
            <th>Max Seats</th>
            <td><input type="number" name="max_seats" value="1" min="1" max="999"></td>
          </tr>

          <tr>
            <th>Expires At</th>
            <td><input type="date" name="expires_at" value=""></td>
          </tr>

          <tr>
            <th>Key Prefix (optional)</th>
            <td><input type="text" name="prefix" value="BP-" class="regular-text"></td>
          </tr>

          <tr>
            <th>Key Format</th>
            <td class="description">Generated keys look like: BP-XXXXXXXX-XXXXXXXX-XXXXXXXX</td>
          </tr>
        </table>

        <?php submit_button('Generate & Download CSV'); ?>
      </form>
    </div>
    <?php
  }

  public static function handle_bulk_generate(): void {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('bpls_bulk_generate');

    $count = max(1, min(5000, (int)($_POST['count'] ?? 100)));
    $plan = sanitize_text_field($_POST['plan_name'] ?? 'Standard');
    $customer_email = sanitize_email($_POST['customer_email'] ?? '');
    $expires_at = sanitize_text_field($_POST['expires_at'] ?? '');
    $max_seats = max(1, min(999, (int)($_POST['max_seats'] ?? 1)));
    $prefix = sanitize_text_field($_POST['prefix'] ?? 'BP-');

    $product_ids_raw = (string)($_POST['product_ids'] ?? "bookpoint");
    $product_ids = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $product_ids_raw)))));
    if (empty($product_ids)) $product_ids = ['bookpoint'];

    $rows = [];
    for ($i=0; $i<$count; $i++) {
      $key = self::generate_license_key($prefix);

      $post_id = wp_insert_post([
        'post_type' => self::CPT,
        'post_status' => 'publish',
        'post_title' => $plan . ' - ' . $key,
      ], true);

      if (is_wp_error($post_id)) continue;

      update_post_meta($post_id, 'license_key', $key);
      update_post_meta($post_id, 'status', 'active');
      update_post_meta($post_id, 'expires_at', $expires_at);
      update_post_meta($post_id, 'max_seats', $max_seats);
      update_post_meta($post_id, 'product_ids', $product_ids);
      update_post_meta($post_id, 'plan_name', $plan);
      update_post_meta($post_id, 'customer_email', $customer_email);
      update_post_meta($post_id, 'bound_sites', []);

      $rows[] = [
        'license_key' => $key,
        'plan' => $plan,
        'expires_at' => $expires_at,
        'max_seats' => $max_seats,
        'product_ids' => implode('|', $product_ids),
        'customer_email' => $customer_email,
        'admin_edit_url' => get_edit_post_link($post_id, ''),
      ];
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="bookpoint-licenses-' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['license_key','plan','expires_at','max_seats','product_ids','customer_email','admin_edit_url']);
    foreach ($rows as $r) fputcsv($out, $r);
    fclose($out);
    exit;
  }

  private static function generate_license_key(string $prefix = 'BP-'): string {
    $parts = [];
    for ($i=0; $i<3; $i++) {
      $parts[] = strtoupper(bin2hex(random_bytes(4)));
    }
    return $prefix . implode('-', $parts);
  }

  public static function shortcode_portal(): string {
    $token = sanitize_text_field($_GET['bpls_token'] ?? '');
    $html = '<div class="bpls-portal" style="max-width:880px;margin:0 auto;padding:14px;">';

    $msg = sanitize_text_field($_GET['bpls_msg'] ?? '');
    if ($msg) {
      $html .= '<p style="padding:10px;border:1px solid #ddd;border-radius:10px;background:#fafafa;">'.esc_html($msg).'</p>';
    }

    $email = null;
    if ($token !== '') {
      $email = self::portal_email_from_token($token);
      if ($email) {
        wp_safe_redirect(remove_query_arg(['bpls_token']));
        exit;
      }
    }

    if (!$email) {
      $email = self::portal_current_email();
    }

    if (!$email) {
      $action = esc_url(admin_url('admin-post.php'));
      $html .= '<h2>License Portal</h2>';
      $html .= '<p>Enter your email to receive a secure login link.</p>';
      $html .= '<form method="post" action="'.$action.'">';
      $html .= wp_nonce_field('bpls_portal_send_link', 'bpls_nonce', true, false);
      $html .= '<input type="hidden" name="action" value="bpls_portal_send_link">';
      $html .= '<input type="email" name="email" required style="width:100%;max-width:420px;padding:10px;"> ';
      $html .= '<button type="submit" style="padding:10px 14px;">Send Login Link</button>';
      $html .= '</form>';
      return $html . '</div>';
    }

    $licenses = self::find_licenses_by_email($email);

    $html .= '<h2>My Licenses</h2>';
    $html .= '<p><strong>Email:</strong> '.esc_html($email).'</p>';

    $action = esc_url(admin_url('admin-post.php'));
    $html .= '<hr style="margin:18px 0;">';
    $html .= '<h3>Change Email</h3>';
    $html .= '<p class="description">Request moving licenses to a new email (confirmation required).</p>';
    $html .= '<form method="post" action="'.$action.'">';
    $html .= wp_nonce_field('bpls_portal_change_email', 'bpls_nonce', true, false);
    $html .= '<input type="hidden" name="action" value="bpls_portal_change_email_request">';
    $html .= '<input type="email" name="new_email" placeholder="new email" required style="width:100%;max-width:420px;padding:10px;">';
    $html .= '<p style="margin:10px 0 0;">';
    $html .= '<label><input type="checkbox" name="all_licenses" value="1" checked> Move all my licenses</label>';
    $html .= '</p>';
    $html .= '<button type="submit" style="padding:10px 14px;margin-top:10px;">Send Confirmation</button>';
    $html .= '</form>';

    if (empty($licenses)) {
      $html .= '<p>No licenses found for this email.</p>';
      return $html . '</div>';
    }

    $html .= '<div style="display:grid;gap:14px;">';
    foreach ($licenses as $lic) {
      $key = (string)get_post_meta($lic->ID, 'license_key', true);
      $plan = (string)get_post_meta($lic->ID, 'plan_name', true);
      $expires = (string)get_post_meta($lic->ID, 'expires_at', true);
      $max_seats = (int)get_post_meta($lic->ID, 'max_seats', true);
      $bound = self::get_bound_sites($lic->ID);

      $html .= '<div style="border:1px solid #e5e5e5;border-radius:12px;padding:14px;background:#fff;">';
      $html .= '<div><strong>Plan:</strong> '.esc_html($plan ?: '-').'</div>';
      $html .= '<div><strong>License Key:</strong> <code>'.esc_html($key).'</code></div>';
      $html .= '<div><strong>Expires:</strong> '.esc_html($expires ?: '-').'</div>';
      $html .= '<div><strong>Seats:</strong> '.esc_html((string)count($bound)).' / '.esc_html((string)max(1,$max_seats)).'</div>';

      $dl = esc_url(add_query_arg([
        'action' => 'bpls_portal_download',
        'license_id' => (int)$lic->ID
      ], admin_url('admin-post.php')));

      $html .= '<p style="margin-top:10px;">'
        . '<a href="'.$dl.'" style="display:inline-block;padding:8px 12px;border:1px solid #ddd;border-radius:8px;text-decoration:none;">Download Plan Info</a>'
        . '</p>';

      if (!empty($bound)) {
        $html .= '<h4 style="margin-top:12px;">Bound Sites</h4>';
        $html .= '<ul style="margin:8px 0;padding-left:18px;">';

        foreach ($bound as $seat) {
          $site = (string)($seat['site'] ?? '');
          $fs = (string)($seat['first_seen'] ?? '');
          $ls = (string)($seat['last_seen'] ?? '');

          $revoke_url = esc_url(admin_url('admin-post.php'));
          $html .= '<li style="margin:6px 0;">';
          $html .= '<code>'.esc_html($site).'</code> <small>(first: '.esc_html($fs).', last: '.esc_html($ls).')</small>';

          $html .= '<form method="post" action="'.$revoke_url.'" style="display:inline-block;margin-left:10px;">';
          $html .= wp_nonce_field('bpls_portal_revoke', 'bpls_nonce', true, false);
          $html .= '<input type="hidden" name="action" value="bpls_portal_revoke">';
          $html .= '<input type="hidden" name="token" value="'.esc_attr($token).'">';
          $html .= '<input type="hidden" name="license_id" value="'.esc_attr((string)$lic->ID).'">';
          $html .= '<input type="hidden" name="site" value="'.esc_attr($site).'">';
          $html .= '<button type="submit" style="padding:6px 10px;" onclick="return confirm(\'Revoke this site seat?\');">Revoke</button>';
          $html .= '</form>';

          $html .= '</li>';
        }

        $html .= '</ul>';
      } else {
        $html .= '<p style="margin-top:10px;">No bound sites yet.</p>';
      }

      $html .= '</div>';
    }
    $html .= '</div>';

    $logout_url = esc_url(admin_url('admin-post.php?action=bpls_portal_logout'));
    $html .= '<p style="margin-top:14px;"><a href="'.$logout_url.'">Log out</a></p>';

    return $html . '</div>';
  }

  public static function portal_send_link(): void {
    if (!isset($_POST['bpls_nonce']) || !wp_verify_nonce($_POST['bpls_nonce'], 'bpls_portal_send_link')) {
      wp_die('Bad nonce');
    }

    $email = sanitize_email($_POST['email'] ?? '');
    if (!$email || !is_email($email)) {
      wp_safe_redirect(wp_get_referer() ?: home_url('/'));
      exit;
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $rl = 'bpls_portal_rl_' . md5($ip);
    $hits = (int)get_transient($rl);
    $hits++;
    set_transient($rl, $hits, 60);
    if ($hits > 10) {
      wp_safe_redirect(add_query_arg(['bpls_msg'=>'rate_limited'], wp_get_referer() ?: home_url('/')));
      exit;
    }

    global $wpdb;
    $table = $wpdb->prefix . 'bpls_portal_tokens';

    $token = bin2hex(random_bytes(16));
    $hash = hash('sha256', $token);

    $now = current_time('mysql');
    $exp = gmdate('Y-m-d H:i:s', time() + 15 * MINUTE_IN_SECONDS);

    $wpdb->insert($table, [
      'email' => $email,
      'token_hash' => $hash,
      'created_at' => $now,
      'expires_at' => $exp,
      'used' => 0,
      'ip' => $ip,
    ], ['%s','%s','%s','%s','%d','%s']);

    $portal_url = add_query_arg(['bpls_token' => $token], wp_get_referer() ?: home_url('/'));

    $subject = 'Your BookPoint License Portal Link';
    $message = "Open this link to access your licenses (valid for 15 minutes):\n\n" . $portal_url;

    wp_mail($email, $subject, $message);

    wp_safe_redirect(add_query_arg(['bpls_msg'=>'sent'], wp_get_referer() ?: home_url('/')));
    exit;
  }

  private static function portal_email_from_token(string $token): ?string {
    $token = trim($token);
    if ($token === '') return null;

    global $wpdb;
    $table = $wpdb->prefix . 'bpls_portal_tokens';

    $hash = hash('sha256', $token);
    $row = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$table} WHERE token_hash = %s AND used = 0 LIMIT 1",
      $hash
    ), ARRAY_A);

    if (!$row) return null;

    $exp_ts = strtotime((string)$row['expires_at']);
    if (!$exp_ts || time() > $exp_ts) return null;

    $wpdb->update($table, ['used'=>1], ['id'=>(int)$row['id']], ['%d'], ['%d']);

    $email = (string)$row['email'];
    self::create_portal_session($email);

    return $email;
  }

  private static function create_portal_session(string $email): void {
    $email = strtolower(trim($email));
    if ($email === '') return;

    global $wpdb;
    $table = $wpdb->prefix . 'bpls_portal_sessions';

    $session = bin2hex(random_bytes(24));
    $hash = hash('sha256', $session);

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    $now = current_time('mysql');
    $exp = gmdate('Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS);

    $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE email = %s", $email));

    $wpdb->insert($table, [
      'email' => $email,
      'session_hash' => $hash,
      'created_at' => $now,
      'expires_at' => $exp,
      'ip' => $ip,
      'user_agent' => $ua,
    ], ['%s','%s','%s','%s','%s','%s']);

    $secure = is_ssl();
    $httponly = true;
    $path = COOKIEPATH ?: '/';
    $domain = COOKIE_DOMAIN ?: '';

    setcookie(self::COOKIE_NAME, $session, [
      'expires' => time() + 2 * HOUR_IN_SECONDS,
      'path' => $path,
      'domain' => $domain,
      'secure' => $secure,
      'httponly' => $httponly,
      'samesite' => 'Lax',
    ]);
  }

  private static function portal_current_email(): ?string {
    $cookie = (string)($_COOKIE[self::COOKIE_NAME] ?? '');
    if ($cookie === '') return null;

    global $wpdb;
    $table = $wpdb->prefix . 'bpls_portal_sessions';

    $hash = hash('sha256', $cookie);
    $row = $wpdb->get_row($wpdb->prepare(
      "SELECT email, expires_at FROM {$table} WHERE session_hash = %s LIMIT 1",
      $hash
    ), ARRAY_A);

    if (!$row) return null;

    $exp_ts = strtotime((string)$row['expires_at']);
    if (!$exp_ts || time() > $exp_ts) return null;

    return (string)$row['email'];
  }

  private static function portal_logout(): void {
    global $wpdb;
    $table = $wpdb->prefix . 'bpls_portal_sessions';

    $cookie = (string)($_COOKIE[self::COOKIE_NAME] ?? '');
    if ($cookie !== '') {
      $hash = hash('sha256', $cookie);
      $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE session_hash = %s", $hash));
    }

    setcookie(self::COOKIE_NAME, '', time() - 3600, COOKIEPATH ?: '/', COOKIE_DOMAIN ?: '');
  }

  private static function find_licenses_by_email(string $email): array {
    $email = strtolower(trim($email));
    if ($email === '') return [];

    $q = new WP_Query([
      'post_type' => self::CPT,
      'posts_per_page' => 50,
      'post_status' => 'publish',
      'meta_query' => [
        [
          'key' => 'customer_email',
          'value' => $email,
          'compare' => '=',
        ]
      ]
    ]);

    return $q->posts ?: [];
  }

  public static function portal_revoke(): void {
    if (!isset($_POST['bpls_nonce']) || !wp_verify_nonce($_POST['bpls_nonce'], 'bpls_portal_revoke')) {
      wp_die('Bad nonce');
    }

    $token = sanitize_text_field($_POST['token'] ?? '');
    $license_id = (int)($_POST['license_id'] ?? 0);
    $site = strtolower(trim((string)($_POST['site'] ?? '')));

    if ($token === '' || $license_id <= 0 || $site === '') {
      wp_safe_redirect(wp_get_referer() ?: home_url('/'));
      exit;
    }

    $bound = self::get_bound_sites($license_id);
    $bound2 = array_values(array_filter($bound, function($seat) use ($site) {
      return strtolower((string)($seat['site'] ?? '')) !== $site;
    }));
    self::save_bound_sites($license_id, $bound2);

    $key = (string)get_post_meta($license_id, 'license_key', true);
    self::audit($key, 'portal', $site, 'valid', 'Seat revoked by customer');

    wp_safe_redirect(wp_get_referer() ?: home_url('/'));
    exit;
  }

  public static function portal_logout_handler(): void {
    self::portal_logout();
    wp_safe_redirect(wp_get_referer() ?: home_url('/'));
    exit;
  }

  public static function portal_download_plan(): void {
    $email = self::portal_current_email();
    if (!$email) wp_die('Not authorized');

    $license_id = (int)($_GET['license_id'] ?? 0);
    if ($license_id <= 0) wp_die('Bad request');

    $owner = strtolower((string)get_post_meta($license_id, 'customer_email', true));
    if ($owner !== strtolower($email)) wp_die('Forbidden');

    $key = (string)get_post_meta($license_id, 'license_key', true);
    $plan = (string)get_post_meta($license_id, 'plan_name', true);
    $expires = (string)get_post_meta($license_id, 'expires_at', true);
    $max_seats = (int)get_post_meta($license_id, 'max_seats', true);
    $products = get_post_meta($license_id, 'product_ids', true);
    if (!is_array($products)) $products = [];

    $html = '<!doctype html><html><head><meta charset="utf-8"><title>BookPoint Plan Info</title></head><body style="font-family:Arial;padding:24px;">'
      . '<h1 style="margin:0 0 8px;">BookPoint Plan Info</h1>'
      . '<p style="margin:0 0 18px;color:#444;">Generated: '.esc_html(current_time('mysql')).'</p>'
      . '<div style="border:1px solid #ddd;border-radius:12px;padding:16px;max-width:760px;">'
      . '<p><strong>Customer Email:</strong> '.esc_html($email).'</p>'
      . '<p><strong>Plan:</strong> '.esc_html($plan ?: '-').'</p>'
      . '<p><strong>License Key:</strong> <code>'.esc_html($key).'</code></p>'
      . '<p><strong>Expires:</strong> '.esc_html($expires ?: '-').'</p>'
      . '<p><strong>Seats:</strong> '.esc_html((string)max(1,$max_seats)).'</p>'
      . '<p><strong>Products:</strong> '.esc_html(implode(', ', array_map('strval',$products))).'</p>'
      . '</div>'
      . '</body></html>';

    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="bookpoint-plan-' . $license_id . '.html"');
    echo $html;
    exit;
  }

  public static function portal_change_email_request(): void {
    if (!isset($_POST['bpls_nonce']) || !wp_verify_nonce($_POST['bpls_nonce'], 'bpls_portal_change_email')) {
      wp_die('Bad nonce');
    }

    $old_email = self::portal_current_email();
    if (!$old_email) wp_die('Not authorized');

    $new_email = sanitize_email($_POST['new_email'] ?? '');
    if (!$new_email || !is_email($new_email) || strtolower($new_email) === strtolower($old_email)) {
      wp_safe_redirect(wp_get_referer() ?: home_url('/'));
      exit;
    }

    $licenses = self::find_licenses_by_email($old_email);
    $ids = array_map(fn($p)=> (int)$p->ID, $licenses);
    if (empty($ids)) {
      wp_safe_redirect(add_query_arg(['bpls_msg'=>'no_licenses'], wp_get_referer() ?: home_url('/')));
      exit;
    }

    global $wpdb;
    $table = $wpdb->prefix . 'bpls_email_changes';

    $token = bin2hex(random_bytes(18));
    $hash = hash('sha256', $token);
    $exp = gmdate('Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS);

    $wpdb->insert($table, [
      'old_email' => strtolower($old_email),
      'new_email' => strtolower($new_email),
      'token_hash' => $hash,
      'license_ids' => wp_json_encode($ids),
      'created_at' => current_time('mysql'),
      'expires_at' => $exp,
      'used' => 0,
      'ip' => ($_SERVER['REMOTE_ADDR'] ?? ''),
    ], ['%s','%s','%s','%s','%s','%s','%d','%s']);

    $confirm_url = add_query_arg([
      'action' => 'bpls_portal_change_email_confirm',
      'token' => $token,
    ], admin_url('admin-post.php'));

    $subject = 'Confirm your BookPoint email change';
    $message = "Confirm changing your BookPoint license email to: {$new_email}\n\nOpen link (valid 30 minutes):\n{$confirm_url}";
    wp_mail($new_email, $subject, $message);

    wp_safe_redirect(add_query_arg(['bpls_msg'=>'change_sent'], wp_get_referer() ?: home_url('/')));
    exit;
  }

  public static function portal_change_email_confirm(): void {
    $token = sanitize_text_field($_GET['token'] ?? '');
    if ($token === '') wp_die('Bad request');

    global $wpdb;
    $table = $wpdb->prefix . 'bpls_email_changes';

    $hash = hash('sha256', $token);
    $row = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$table} WHERE token_hash = %s AND used = 0 LIMIT 1",
      $hash
    ), ARRAY_A);

    if (!$row) wp_die('Invalid or already used');

    $exp_ts = strtotime((string)$row['expires_at']);
    if (!$exp_ts || time() > $exp_ts) wp_die('Expired');

    $old_email = (string)$row['old_email'];
    $new_email = (string)$row['new_email'];

    $ids = json_decode((string)$row['license_ids'], true);
    if (!is_array($ids)) $ids = [];

    foreach ($ids as $id) {
      $id = (int)$id;
      if ($id <= 0) continue;
      $owner = strtolower((string)get_post_meta($id, 'customer_email', true));
      if ($owner !== strtolower($old_email)) continue;
      update_post_meta($id, 'customer_email', strtolower($new_email));
    }

    $wpdb->update($table, ['used'=>1], ['id'=>(int)$row['id']], ['%d'], ['%d']);

    self::portal_logout();

    wp_safe_redirect(home_url('/key/?bpls_msg=changed'));
    exit;
  }

  // -----------------------------
  // License Storage (CPT meta)
  // -----------------------------
  private static function find_license_by_key(string $key): ?WP_Post {
    $key = trim($key);
    if ($key === '') return null;

    $q = new WP_Query([
      'post_type' => self::CPT,
      'posts_per_page' => 1,
      'post_status' => 'publish',
      'meta_query' => [
        [
          'key' => 'license_key',
          'value' => $key,
          'compare' => '=',
        ]
      ]
    ]);

    if (!empty($q->posts[0])) return $q->posts[0];
    return null;
  }

  private static function license_status(WP_Post $lic, string $site): array {
    $expires_at = (string)get_post_meta($lic->ID, 'expires_at', true); // YYYY-mm-dd
    $status = (string)get_post_meta($lic->ID, 'status', true); // active|disabled
    $allowed_sites = (string)get_post_meta($lic->ID, 'allowed_sites', true); // newline list OR blank

    if ($status === 'disabled') {
      return ['status' => 'invalid', 'message' => 'License disabled'];
    }

    if ($expires_at !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires_at)) {
      $exp_ts = strtotime($expires_at . ' 23:59:59');
      if ($exp_ts && time() > $exp_ts) {
        return ['status' => 'expired', 'message' => 'License expired', 'expires_at' => $expires_at];
      }
    }

    // optional: allowlist sites
    if ($allowed_sites !== '') {
      $list = array_filter(array_map('trim', preg_split('/\R/', $allowed_sites)));
      if (!empty($list) && !in_array($site, $list, true)) {
        return ['status' => 'invalid', 'message' => 'Site not allowed'];
      }
    }

    return ['status' => 'valid', 'message' => 'OK', 'expires_at' => $expires_at];
  }

  // -----------------------------
  // API: Validate
  // -----------------------------
  public static function api_validate(WP_REST_Request $req) {
    $body = json_decode((string)$req->get_body(), true);
    if (!is_array($body)) $body = [];

    $key = sanitize_text_field($body['license_key'] ?? '');
    $site = esc_url_raw($body['site'] ?? '');
    $product_id = sanitize_text_field($body['product_id'] ?? 'bookpoint');

    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $rl_key = 'bpls_rl_' . md5($ip);
    $hits = (int)get_transient($rl_key);
    $hits++;
    set_transient($rl_key, $hits, 60);

    if ($hits > 60) {
      self::audit($key, $product_id, '', 'invalid', 'Rate limit');
      return new WP_REST_Response(['ok'=>false,'status'=>'invalid','message'=>'Rate limited'], 429);
    }

    // Normalize site to host (recommended)
    $site_host = parse_url($site, PHP_URL_HOST);
    $site_norm = $site_host ? strtolower($site_host) : strtolower(trim($site));

    $lic = self::find_license_by_key($key);
    if (!$lic) {
      self::audit($key, $product_id, $site_norm, 'invalid', 'Invalid license key');
      return rest_ensure_response([
        'ok' => false,
        'status' => 'invalid',
        'message' => 'Invalid license key',
      ]);
    }

    $st = self::license_status($lic, $site_norm);
    if ($st['status'] !== 'valid') {
      self::audit($key, $product_id, $site_norm, $st['status'], $st['message']);
      return rest_ensure_response([
        'ok' => false,
        'status' => $st['status'],
        'message' => $st['message'],
        'expires_at' => $st['expires_at'] ?? '',
      ]);
    }

    if (!self::license_allows_product($lic->ID, $product_id)) {
      self::audit($key, $product_id, $site_norm, 'invalid', 'Product not allowed');
      return rest_ensure_response([
        'ok' => false,
        'status' => 'invalid',
        'message' => 'Product not allowed',
        'expires_at' => $st['expires_at'] ?? '',
      ]);
    }

    $seat = self::touch_or_bind_site($lic->ID, $site_norm);
    if (!$seat['ok']) {
      self::audit($key, $product_id, $site_norm, 'invalid', $seat['message']);
      return rest_ensure_response([
        'ok' => false,
        'status' => 'invalid',
        'message' => $seat['message'],
        'expires_at' => $st['expires_at'] ?? '',
      ]);
    }

    self::audit($key, $product_id, $site_norm, 'valid', 'OK');
    return rest_ensure_response([
      'ok' => true,
      'status' => 'valid',
      'message' => 'OK',
      'expires_at' => $st['expires_at'] ?? '',
    ]);
  }

  // -----------------------------
  // API: Updates
  // -----------------------------
  public static function api_updates(WP_REST_Request $req) {
    $info = (int)$req->get_param('info');
    $current = sanitize_text_field((string)$req->get_param('version'));
    $site = esc_url_raw((string)$req->get_param('site'));
    $key = sanitize_text_field((string)$req->get_param('license_key'));
    $product_id = sanitize_text_field((string)$req->get_param('product_id'));
    if ($product_id === '') $product_id = 'bookpoint';

    $latest = (string)get_option(self::OPT_LATEST_VERSION, '5.0.0');

    // Optional: require valid license to see package link
    $package = '';
    $lic = self::find_license_by_key($key);
    if ($lic) {
      $site_host = parse_url($site, PHP_URL_HOST);
      $site_norm = $site_host ? strtolower($site_host) : strtolower(trim($site));
      $st = self::license_status($lic, $site_norm);
      if ($st['status'] === 'valid' && self::license_allows_product($lic->ID, $product_id)) {
        $seat = self::touch_or_bind_site($lic->ID, $site_norm);
        if ($seat['ok']) {
          $package = self::build_signed_download_url('bookpoint.zip', $site_norm);
        }
      }
      self::audit($key, $product_id, $site_norm, $package ? 'valid' : 'invalid', $package ? 'Update package issued' : 'No package');
    }

    // If no update available, WP expects empty response or same version; we return minimal.
    $sections = [
      'description' => 'BookPoint plugin updates.',
      'changelog' => 'See release notes on your site.',
    ];

    $resp = [
      'new_version' => $latest,
      'package' => $package,
      'requires' => '6.0',
      'tested' => '6.6',
      'author' => 'BookPoint',
      'homepage' => '',
      'sections' => $sections,
    ];

    // If only plugin info requested, still return same structure (WP uses plugin_info filter)
    return rest_ensure_response($resp);
  }

  // -----------------------------
  // Protected Download
  // -----------------------------
  private static function build_signed_download_url(string $file, string $site_norm): string {
    $secret = (string)get_option(self::OPT_SECRET, '');
    $exp = time() + 15 * MINUTE_IN_SECONDS;

    // include site in signature to lock link to that site
    $payload = $file . '|' . $exp . '|' . $site_norm;
    $sig = hash_hmac('sha256', $payload, $secret);

    // Serve from this WP site endpoint
    return add_query_arg([
      'bpls_download' => 1,
      'file' => rawurlencode($file),
      'exp' => $exp,
      'site' => rawurlencode($site_norm),
      'sig' => $sig,
    ], home_url('/'));
  }

  public static function maybe_serve_download(): void {
    if ((int)($_GET['bpls_download'] ?? 0) !== 1) return;

    $file = sanitize_text_field((string)($_GET['file'] ?? ''));
    $exp  = (int)($_GET['exp'] ?? 0);
    $site = sanitize_text_field((string)($_GET['site'] ?? ''));
    $sig  = sanitize_text_field((string)($_GET['sig'] ?? ''));

    if ($file === '' || $exp <= 0 || $site === '' || $sig === '') {
      status_header(400); exit('Bad request');
    }
    if (time() > $exp) {
      status_header(403); exit('Expired');
    }

    $secret = (string)get_option(self::OPT_SECRET, '');
    $payload = $file . '|' . $exp . '|' . $site;
    $check = hash_hmac('sha256', $payload, $secret);
    if (!hash_equals($check, $sig)) {
      status_header(403); exit('Invalid signature');
    }

    // OPTION A: Serve ZIP from uploads directory on this server:
    $upload = wp_upload_dir();
    $path = trailingslashit($upload['basedir']) . 'bookpoint-zips/' . basename($file);

    if (!file_exists($path)) {
      status_header(404); exit('File not found');
    }

    // Output file
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
  }
}

BPLS_Server::init();
