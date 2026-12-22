<?php
/** Whole-CRM, per-user maintenance access. Normal permissions remain authoritative. */
if (!defined('ABSPATH')) { exit; }

final class SN_Maintenance
{
    public const OPTION = 'sn_maintenance_settings';
    private static bool $registered = false;
    private static int $cookie_user = 0;

    public static function register(): void
    {
        if (self::$registered) { return; }
        self::$registered = true;
        if (self::settings()['enabled'] && !defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        add_action('init', [self::class, 'guard_request'], -1000);
        add_action('template_redirect', [self::class, 'guard_front'], -1000);
        add_filter('rest_pre_dispatch', [self::class, 'guard_rest'], -1000, 3);
        add_filter('authenticate', [self::class, 'authenticate'], PHP_INT_MAX, 3);
        add_action('set_auth_cookie', [self::class, 'cookie_target'], PHP_INT_MAX, 6);
        add_action('set_logged_in_cookie', [self::class, 'cookie_target'], PHP_INT_MAX, 6);
        add_filter('send_auth_cookies', [self::class, 'auth_cookies'], PHP_INT_MAX, 6);
        add_action('admin_menu', [self::class, 'menu'], 99);
        add_action('admin_post_sn_maintenance_save', [self::class, 'save']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public static function settings(): array
    {
        $raw = get_option(self::OPTION, []);
        $raw = is_array($raw) ? $raw : [];
        $ids = is_array($raw['users'] ?? null) ? $raw['users'] : [];
        $ids = array_values(array_unique(array_filter(array_map(static fn($v) => is_scalar($v) && ctype_digit((string)$v) ? (int)$v : 0, $ids))));
        return ['enabled' => ($raw['enabled'] ?? false) === true,
            'users' => $ids, 'message' => is_string($raw['message'] ?? null) && trim($raw['message']) !== '' ? $raw['message'] : 'CRM در حال نگهداری است. لطفاً بعداً مراجعه کنید.'];
    }

    public static function allowed($user = null): bool
    {
        $settings = self::settings();
        if (!$settings['enabled']) { return true; }
        $user = $user ?? wp_get_current_user();
        if (!$user instanceof WP_User || $user->ID < 1 || !$user->exists()) { return false; }
        return user_can($user, 'manage_options') || in_array((int)$user->ID, $settings['users'], true);
    }

    private static function server_job(): bool
    {
        return (defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON);
    }

    private static function scalar(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? wp_unslash($values[$key]) : '';
    }

    private static function script(string $name): bool
    {
        return realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(ABSPATH.$name)
            && is_file(ABSPATH.$name);
    }

    private static function rest_request(): bool
    {
        if (is_admin() || wp_doing_ajax()) { return false; }
        if (self::scalar($_GET, 'rest_route') !== '') { return true; }
        $path = (string)wp_parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $prefix = (string)wp_parse_url(rest_url(), PHP_URL_PATH);
        return $prefix !== '' && $prefix !== '/' && str_starts_with(trailingslashit($path), trailingslashit($prefix));
    }

    private static function wordpress_login_route(): bool
    {
        if (self::script('wp-login.php')) { return true; }
        if (is_admin() || wp_doing_ajax() || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) { return false; }
        // Renamed login plugins dispatch wp-login.php from index.php at wp_loaded.
        // Reuse the filtered WordPress URL, not a hardcoded slug or SCRIPT_FILENAME.
        $url = wp_login_url();
        $host = (string)wp_parse_url($url, PHP_URL_HOST);
        if ($host === '' || strcasecmp($host, (string)wp_parse_url(home_url(), PHP_URL_HOST)) !== 0
            || !in_array(strtolower((string)wp_parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) { return false; }
        $path = untrailingslashit(rawurldecode((string)wp_parse_url($url, PHP_URL_PATH)));
        $request = untrailingslashit(rawurldecode((string)wp_parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)));
        if ($path !== $request) { return false; }
        $fixed = [];
        parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $fixed);
        if (($path === '' || $path === '/') && !$fixed) { return false; }
        foreach ($fixed as $key => $value) {
            if (!is_string($value) || !isset($_GET[$key]) || !is_string($_GET[$key]) || wp_unslash($_GET[$key]) !== $value) { return false; }
        }
        return true;
    }

    private static function wordpress_login_parameters(): bool
    {
        if (isset($_REQUEST['action']) && !is_string($_REQUEST['action'])) { return false; }
        if (!in_array(self::scalar($_REQUEST, 'action'), ['', 'login', 'logout'], true)) { return false; }
        if (self::script('wp-login.php')) { return true; }
        $fixed = [];
        parse_str((string)wp_parse_url(wp_login_url(), PHP_URL_QUERY), $fixed);
        $keys = array_merge(array_keys($fixed), ['action','redirect_to','reauth','loggedout','checkemail','wp_lang','interim-login','customize-login','_wpnonce','login','testcookie']);
        foreach ($_GET as $key => $value) { if (!is_string($value) || !in_array($key, $keys, true)) { return false; } }
        return in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','POST','HEAD'], true);
    }

    private static function login_request(): bool
    {
        $action = self::scalar($_REQUEST, 'action');
        if (self::wordpress_login_route()) { return self::wordpress_login_parameters(); }
        if (self::script('wp-admin/admin-post.php')) {
            $logins = ['sn_seller_login', 'sn_financial_login', 'sn_my_panel_login', 'sn_unified_login', 'sn_supervisor_login', 'sn_sales_manager_login'];
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($action, $logins, true)) { return true; }
            return in_array($action, ['sn_seller_logout', 'sn_financial_logout'], true);
        }
        // These exact existing OTP handlers check the target user before sending
        // a code or establishing a session. No wildcard third-party AJAX bypass.
        if (wp_doing_ajax()) { return in_array($action, ['sn_customer_portal_send_otp', 'sn_customer_portal_verify_otp'], true); }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || $_POST || is_admin()) { return false; }
        if (is_user_logged_in()) { return false; }
        foreach ($_GET as $value) { if (!is_string($value)) { return false; } }
        if (array_diff(array_keys($_GET), ['page_id', 'sn_err', 'redirect_to', 'reauth'])) { return false; }
        // Reuse existing staff login pages; do not make a parallel sign-in form.
        $options = ['sn_login_page_id','sn_auth_page_id','sn_supervisor_auth_page_id','sn_sales_manager_auth_page_id','sn_financial_auth_page_id','sn_biavin_customer_portal_page_id'];
        $path = untrailingslashit((string)wp_parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
        foreach ($options as $option) {
            $id = (int)get_option($option, 0);
            if ($id < 1) { continue; }
            $url = get_permalink($id);
            if (!$url) { continue; }
            $target = untrailingslashit((string)wp_parse_url($url, PHP_URL_PATH));
            if (self::scalar($_GET, 'page_id') !== '' && self::scalar($_GET, 'page_id') !== (string)$id) { continue; }
            $query = (string)wp_parse_url($url, PHP_URL_QUERY);
            if ($query !== '') {
                parse_str($query, $vars);
                if (($vars['page_id'] ?? '') != $id || self::scalar($_GET, 'page_id') !== (string)$id) { continue; }
            } elseif ($target === '' || $target === '/') { continue; }
            if ($path === $target) { return true; }
        }
        return false;
    }

    private static function gateway_return(): bool
    {
        // Invoke only the existing verifier, never an entire exempt web request.
        if (is_admin() || wp_doing_ajax() || self::rest_request() || self::scalar($_REQUEST, 'action') !== ''
            || self::script('wp-login.php') || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) { return false; }
        $invoice = self::scalar($_GET, 'invoice_id');
        return self::scalar($_GET, 'sn_callback') !== '' && ctype_digit($invoice) && (int)$invoice > 0;
    }

    public static function guard_request(): void
    {
        if (!self::settings()['enabled'] || self::server_job()) { return; }
        nocache_headers();
        if (self::allowed()) { return; }
        if (self::wordpress_login_route()) {
            if (self::wordpress_login_parameters()) {
                // Core's default action is login. Renamed-login plugins may otherwise
                // redirect a denied existing session to blocked wp-admin before reauth.
                if (is_user_logged_in() && !isset($_REQUEST['action'])) { $_REQUEST['action'] = 'login'; }
                return;
            }
            self::deny();
        }
        if (self::gateway_return() && function_exists('sn_bootstrap_plugin_instance')) {
            // All authority, signature, amount, stage and replay checks remain
            // in the original handler, which finishes with a safe redirect.
            sn_bootstrap_plugin_instance(false)->handle_zarinpal_callback();
            self::deny();
        }
        if (self::login_request()) { return; }
        if (self::rest_request() && self::scalar($_REQUEST, 'action') === '' && !isset($_GET['wc-ajax']) && !isset($_GET['wc-api'])) { return; }
        self::deny();
    }

    public static function guard_front(): void
    {
        if (!self::settings()['enabled'] || self::server_job() || self::allowed()) { return; }
        if (self::wordpress_login_route() && self::wordpress_login_parameters()) { return; }
        // A forged REST-looking URL must not fall through to a normal page.
        if (self::login_request() && !is_user_logged_in()) { return; }
        self::deny();
    }

    public static function guard_rest($result, $server, $request)
    {
        if (!self::settings()['enabled'] || self::server_job() || self::allowed()) { return $result; }
        return new WP_Error('sn_maintenance', self::settings()['message'], ['status' => 503]);
    }

    public static function authenticate($user, $username, $password)
    {
        if ($user instanceof WP_User && !self::allowed($user)) {
            return new WP_Error('sn_maintenance', self::settings()['message']);
        }
        return $user;
    }

    public static function cookie_target($cookie, $expire, $expiration, $user_id, $scheme, $token = ''): void
    {
        // Pre-6.2 WordPress sends only the boolean to send_auth_cookies.
        self::$cookie_user = (int)$user_id;
    }

    public static function auth_cookies($send, $expire = 0, $expiration = 0, $user_id = null, $scheme = '', $token = ''): bool
    {
        $target = $user_id === null ? self::$cookie_user : (int)$user_id;
        self::$cookie_user = 0;
        // Cookie clearing must remain possible for users now denied access.
        if ($target === 0) { return (bool)$send; }
        return (bool)$send && self::allowed(get_user_by('id', $target));
    }

    public static function assert_login(WP_User $user): void
    {
        if (!self::allowed($user)) { self::deny(); }
    }

    public static function deny(): void
    {
        nocache_headers();
        if (!headers_sent()) { status_header(503); header('Retry-After: 300'); }
        $message = self::settings()['message'];
        if (wp_doing_ajax()) {
            wp_send_json(['success' => false, 'code' => 'sn_maintenance', 'message' => $message,
                'data' => ['message' => $message, 'maintenance' => true]], 503);
        }
        $login = function_exists('sn_crm_login_url') ? sn_crm_login_url() : wp_login_url();
        $body = '<h1>حالت نگهداری CRM</h1><p>'.esc_html($message).'</p>'
            .'<p><a href="'.esc_url($login).'">ورود کاربران مجاز</a> · <a href="'.esc_url(wp_login_url('', true)).'">ورود مدیر</a></p>';
        if (is_user_logged_in()) { $body .= '<p><a href="'.esc_url(wp_logout_url($login)).'">خروج از حساب فعلی</a></p>'; }
        wp_die($body, 'حالت نگهداری CRM', ['response' => 503, 'text_direction' => 'rtl', 'back_link' => false]);
    }

    public static function menu(): void
    {
        add_submenu_page('sn-dashboard', 'حالت نگهداری CRM', 'حالت نگهداری', 'manage_options', 'sn-maintenance', [self::class, 'render']);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز', '', ['response' => 403]); }
        check_admin_referer('sn_maintenance_save');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { wp_die('روش درخواست نامعتبر است.', '', ['response' => 405]); }
        $settings = self::settings();
        $op = self::scalar($_POST, 'operation');
        if ($op === 'settings') {
            $settings['enabled'] = self::scalar($_POST, 'enabled') === '1';
            $message = sanitize_textarea_field(self::scalar($_POST, 'message'));
            $settings['message'] = function_exists('mb_substr') ? mb_substr($message, 0, 500) : substr($message, 0, 500);
        } elseif (in_array($op, ['add', 'remove'], true)) {
            $raw = self::scalar($_POST, 'user_id');
            $id = ctype_digit($raw) ? (int)$raw : 0;
            if ($id < 1 || ($op === 'add' && !get_user_by('id', $id))) { wp_die('کاربر معتبر انتخاب نشده است.', '', ['response' => 400]); }
            if ($op === 'add') { $settings['users'][] = $id; }
            else { $settings['users'] = array_values(array_diff($settings['users'], [$id])); }
            $settings['users'] = array_values(array_unique($settings['users']));
        } else { wp_die('عملیات نامعتبر است.', '', ['response' => 400]); }
        $settings['updated_by'] = get_current_user_id();
        $settings['updated_at'] = current_time('mysql', true);
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(admin_url('admin.php?page=sn-maintenance&saved=1'));
        exit;
    }

    public static function notice(): void
    {
        if (current_user_can('manage_options') && self::settings()['enabled']) {
            echo '<div class="notice notice-warning"><p>حالت نگهداری CRM فعال است. <a href="'.esc_url(admin_url('admin.php?page=sn-maintenance')).'">مدیریت دسترسی و غیرفعال‌سازی</a></p></div>';
        }
    }

    private static function user_button(int $id, string $op, string $label): void
    {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('sn_maintenance_save');
        echo '<input type="hidden" name="action" value="sn_maintenance_save"><input type="hidden" name="operation" value="'.esc_attr($op).'">'
            .'<input type="hidden" name="user_id" value="'.esc_attr((string)$id).'"><button class="button">'.esc_html($label).'</button></form>';
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز', '', ['response' => 403]); }
        $settings = self::settings();
        echo '<div class="wrap" dir="rtl"><h1>حالت نگهداری CRM</h1><p>هنگام فعال‌بودن، فقط مدیران و افراد این فهرست وارد CRM می‌شوند؛ مجوزهای کاری هر شخص همان مجوزهای قبلی اوست. نشست‌های بازِ افراد دیگر نیز دسترسی ندارند.</p>';
        echo '<p>ثبت نتیجهٔ پرداخت‌های قبلی و کارهای زمان‌بندی‌شده ادامه دارد. اضافه‌کردن کاربر به این فهرست، مجوز مالی یا مدیریتی جدیدی به او نمی‌دهد.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('sn_maintenance_save');
        echo '<input type="hidden" name="action" value="sn_maintenance_save"><input type="hidden" name="operation" value="settings">'
            .'<p><label><input type="checkbox" name="enabled" value="1" '.checked($settings['enabled'], true, false).'> فعال‌کردن حالت نگهداری</label></p>'
            .'<p><label>پیام قابل نمایش<br><textarea name="message" rows="3" cols="70" maxlength="500">'.esc_textarea($settings['message']).'</textarea></label></p>'
            .'<p><button class="button button-primary">ذخیره تنظیمات</button></p></form><hr><h2>افراد مجاز در حالت نگهداری</h2>';
        echo '<table class="widefat striped"><thead><tr><th>شناسه</th><th>نام</th><th>نام کاربری</th><th>عملیات</th></tr></thead><tbody>';
        foreach ($settings['users'] as $id) {
            $user = get_user_by('id', $id);
            echo '<tr><td>'.esc_html((string)$id).'</td><td>'.esc_html($user ? $user->display_name : 'حساب حذف‌شده').'</td><td>'.esc_html($user ? $user->user_login : '—').'</td><td>';
            self::user_button($id, 'remove', 'حذف از فهرست');
            echo '</td></tr>';
        }
        if (!$settings['users']) { echo '<tr><td colspan="4">هنوز فردی انتخاب نشده است؛ مدیران همیشه دسترسی دارند.</td></tr>'; }
        echo '</tbody></table><h2>افزودن کاربر</h2><form method="get"><input type="hidden" name="page" value="sn-maintenance">';
        $q = trim(self::scalar($_GET, 'user_search'));
        echo '<label>نام، نام کاربری، ایمیل یا شناسهٔ عددی <input name="user_search" value="'.esc_attr($q).'" maxlength="100"></label> <button class="button">جستجو</button></form>';
        if ($q !== '' && strlen($q) <= 200) {
            $users = ctype_digit($q) && get_user_by('id', (int)$q) ? [get_user_by('id', (int)$q)] : get_users(['search' => '*'.$q.'*', 'search_columns' => ['display_name','user_login','user_email'], 'number' => 30, 'orderby' => 'display_name']);
            echo '<p>حداکثر ۳۰ نتیجه نمایش داده می‌شود؛ برای نتیجهٔ دقیق‌تر نام یا شناسه را کامل‌تر وارد کنید.</p><table class="widefat striped"><thead><tr><th>شناسه</th><th>نام</th><th>نام کاربری</th><th>عملیات</th></tr></thead><tbody>';
            foreach ($users as $user) {
                echo '<tr><td>'.esc_html((string)$user->ID).'</td><td>'.esc_html($user->display_name).'</td><td>'.esc_html($user->user_login).'</td><td>';
                if (user_can($user, 'manage_options')) { echo 'مدیر؛ دسترسی همیشگی'; }
                elseif (in_array((int)$user->ID, $settings['users'], true)) { echo 'در فهرست است'; }
                else { self::user_button((int)$user->ID, 'add', 'افزودن به افراد مجاز'); }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }
}
