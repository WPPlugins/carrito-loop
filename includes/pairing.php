<?php
if (!defined('ABSPATH')) {
    exit;
}

function carritoloop_pair_enabled() {
    $value = defined('CARRITOLOOP_UN_CLIC') ? CARRITOLOOP_UN_CLIC : getenv('CARRITOLOOP_UN_CLIC');
    return $value === true || (string) $value === '1';
}

function carritoloop_pair_failure() {
    wp_die(esc_html__('Could not complete the connection. Check both accounts and start again.', 'carrito-loop'));
}

function carritoloop_pair_session() {
    return hash('sha256', wp_get_session_token());
}

function carritoloop_pair_is_post() {
    return isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
        && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) === 'POST';
}

// The calling admin-post handler has verified its own action nonce. Keep valid labels byte-for-byte for the panel hash.
function carritoloop_pair_field($suffix) {
    $key = 'carritoloop_' . $suffix;
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The calling handler has already authenticated the form.
    if (!isset($_POST[$key])) {
        return '';
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reject non-string form data before validating its value.
    if (!is_string($_POST[$key])) {
        carritoloop_pair_failure();
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The regexp validates exact UTF-8 labels without stripping percent escapes from shop names.
    $value = filter_var(wp_unslash($_POST[$key]), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[^\p{Cc}]{0,1024}\z/uD')));
    if ($value === false) {
        carritoloop_pair_failure();
    }
    return $value;
}

function carritoloop_pair_random() {
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

// Only deployment configuration can select the coordinator. Both overrides are
// required together so a staging WordPress cannot mix test and production peers.
function carritoloop_pair_services() {
    $custom_api = defined('CARRITOLOOP_ORIGEN_API');
    $custom_web = defined('CARRITOLOOP_ORIGEN_WEB');
    if ($custom_api !== $custom_web) {
        return false;
    }
    $api = $custom_api ? CARRITOLOOP_ORIGEN_API : 'https://api.carritoloop.com';
    $web = $custom_web ? CARRITOLOOP_ORIGEN_WEB : 'https://carritoloop.com';
    $receiver = defined('CARRITOLOOP_ORIGEN_RECEPTOR') ? CARRITOLOOP_ORIGEN_RECEPTOR : $api;
    foreach (array($api, $web, $receiver) as $origin) {
        if (!is_string($origin) || !preg_match('~^https://([a-z0-9.-]+)$~D', $origin, $m)
            || !filter_var($m[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*$/D', $m[1])) {
            return false;
        }
    }
    return array('api' => $api, 'web' => $web, 'receiver' => $receiver);
}

function carritoloop_pair_post($step, $fields) {
    $services = carritoloop_pair_services();
    if (!$services) {
        return array(0, array());
    }
    try {
        $response = wp_safe_remote_post($services['api'] . '/panel-api/woo/' . $step, array(
            'headers' => array('Content-Type' => 'application/json', 'Accept' => 'application/json'),
            'body' => wp_json_encode($fields), 'redirection' => 0, 'timeout' => $step === 'revocar' ? 2 : 8, 'limit_response_size' => 8192,
        ));
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
    } catch (Throwable $error) {
        // An HTTP filter can throw instead of returning WP_Error. Treat it as an offline peer.
        return array(0, array());
    }
    return array($status, is_array($body) ? $body : array());
}

function carritoloop_pair_notice() {
    ?>
    <p><?php esc_html_e('Connecting shares your store address with Carrito Loop. After approval, this store sends cart contents, checkout emails, WhatsApp consent and phone numbers, order details including contact and payment information, stock updates and erasure requests. The service requires a paid account.', 'carrito-loop'); ?>
        <a href="<?php echo esc_url('https://carritoloop.com/terminos'); ?>"><?php esc_html_e('Terms of service', 'carrito-loop'); ?></a> ·
        <a href="<?php echo esc_url('https://carritoloop.com/privacidad'); ?>"><?php esc_html_e('Privacy policy', 'carrito-loop'); ?></a>
    </p>
    <?php
}

function carritoloop_pair_value($value) {
    return is_string($value) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $value);
}

// Both peers commit to exactly the same HTTPS origin, including after a site move.
function carritoloop_pair_origin() {
    $origin = carritoloop_origin();
    $parts = wp_parse_url(home_url('/'));
    if (!$parts || $parts['scheme'] !== 'https' || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment']) || ($parts['path'] ?? '/') !== '/'
        || isset($parts['port']) || $origin !== 'https://' . strtolower($parts['host'])
        || !filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || rtrim(admin_url(), '/') !== $origin . '/wp-admin') {
        return false;
    }
    return $origin;
}

function carritoloop_pair_hash($value) {
    return rtrim(strtr(base64_encode(hash('sha256', $value, true)), '+/', '-_'), '=');
}

function carritoloop_pair_pending() {
    $pending = get_option('carritoloop_pair_pending', array());
    if (!$pending || $pending['until'] <= time() || $pending['domain'] !== carritoloop_pair_origin()) {
        return array();
    }
    return $pending;
}

function carritoloop_pair_authorize_lease($request) {
    $config = carritoloop_config();
    $challenge = $request->get_param('reto');
    $locator = $request->get_param('localizador');
    $renewal = get_option('carritoloop_renewal', array());
    if (empty($renewal['until']) || $renewal['until'] <= time() || !carritoloop_pair_value($locator)
        || !hash_equals($renewal['hash'], carritoloop_pair_hash($locator)) || empty($config['paired_origin'])
        || $config['paired_origin'] !== carritoloop_pair_origin() || !carritoloop_pair_value($challenge)) {
        return new WP_Error('carritoloop_unavailable', __('Connection unavailable.', 'carrito-loop'), array('status' => 404));
    }
    return $config;
}

function carritoloop_pair_authorize_proof($request) {
    $pending = carritoloop_pair_pending();
    $challenge = $request->get_param('reto');
    if (!$pending || !carritoloop_pair_value($challenge) || !hash_equals($pending['challenge'], $challenge)) {
        return new WP_Error('carritoloop_unavailable', __('Connection unavailable.', 'carrito-loop'), array('status' => 404));
    }
    return $pending;
}

add_action('rest_api_init', static function () {
    if (!carritoloop_pair_enabled()) {
        return;
    }
    // Public discovery only exposes the protocol version.
    register_rest_route('carrito-loop/v1', '/estado', array(
        'methods' => 'GET',
        'permission_callback' => 'carritoloop_pair_enabled',
        'callback' => static function () {
            return new WP_REST_Response(array('protocolo' => 1), 200, array('Cache-Control' => 'no-store'));
        },
    ));
    // The coordinator has no WordPress login. Proof binds a fresh challenge to this exact installation.
    register_rest_route('carrito-loop/v1', '/lease', array(
        'methods' => 'GET',
        'permission_callback' => static function ($request) {
            $result = carritoloop_pair_authorize_lease($request);
            return is_wp_error($result) ? $result : true;
        },
        'callback' => static function ($request) {
            $config = carritoloop_pair_authorize_lease($request);
            if (is_wp_error($config)) {
                return $config;
            }
            $challenge = $request->get_param('reto');
            $proof = carritoloop_pair_mac('lease:' . $config['paired_origin'] . ':' . $challenge, $config);
            return new WP_REST_Response(array('firma' => $proof),
                200, array('Cache-Control' => 'no-store'));
        },
    ));
    // The coordinator must verify the pending challenge before WordPress and Carrito Loop share credentials.
    register_rest_route('carrito-loop/v1', '/proof', array(
        'methods' => 'GET',
        'permission_callback' => static function ($request) {
            $result = carritoloop_pair_authorize_proof($request);
            return is_wp_error($result) ? $result : true;
        },
        'callback' => static function ($request) {
            $pending = carritoloop_pair_authorize_proof($request);
            if (is_wp_error($pending)) {
                return $pending;
            }
            $challenge = $request->get_param('reto');
            return new WP_REST_Response(array('reto' => $challenge, 'state' => $pending['state'],
                'cuentaHash' => $pending['account'] === null ? null : carritoloop_pair_hash($pending['account'] . "\n" . $pending['shop'])),
                200, array('Cache-Control' => 'no-store'));
        },
    ));
});

// Serialize exchanges, renewals and revocations so late responses cannot restore an old configuration.
function carritoloop_pair_locked($callback, $wait = 0) {
    global $wpdb;
    $lock = 'carritoloop_pair_' . substr(hash('sha256', DB_NAME . '|' . $wpdb->options), 0, 44);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Site-wide advisory lock; released by MySQL on connection close.
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $wait)) !== '1') {
        return false;
    }
    try {
        // An earlier read in this PHP request can predate a concurrent exchange,
        // even when the site uses only WordPress's in-process object cache.
        foreach (array('carritoloop_config', 'carritoloop_pair_pending', 'notoptions') as $key) {
            wp_cache_delete($key, 'options');
        }
        return $callback();
    } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release only the lock acquired by this request.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function carritoloop_pair_mac($message, $config) {
    $key = hash('sha256', 'woo:gestion:' . $config['secreto'], true);
    return rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $key, true)), '+/', '-_'), '=');
}

function carritoloop_pair_control($step, $config) {
    $services = carritoloop_pair_services();
    if (!$services || $config['paired_api'] !== $services['api']) {
        return 'retry';
    }
    $fields = array('dominio' => $config['paired_origin'], 'clavePublica' => $config['clavePublica']);
    if ($step === 'renovar') {
        $fields['instante'] = time();
        $fields['firma'] = carritoloop_pair_mac('renovar:' . implode(':', $fields), $config);
        $fields['localizador'] = carritoloop_pair_hash(hash('sha256', 'woo:gestion:' . $config['secreto'], true) . $fields['firma']);
    } else {
        $fields['secreto'] = $config['secreto'];
    }
    if ($step === 'renovar') {
        $renewal = array('hash' => carritoloop_pair_hash($fields['localizador']), 'until' => time() + 15);
        update_option('carritoloop_renewal', $renewal, false);
        try {
            list($status, $body) = carritoloop_pair_post($step, $fields);
        } finally {
            delete_option('carritoloop_renewal');
        }
    } else {
        list($status, $body) = carritoloop_pair_post($step, $fields);
    }
    if ($status === 200 && ($body['ok'] ?? false) === true) {
        return 'ok';
    }
    return $status === 401 ? 'obsolete' : 'retry';
}

function carritoloop_pair_revoke() {
    $config = get_option('carritoloop_config', array());
    try {
        if (!empty($config['paired_origin'])) {
            carritoloop_pair_control('revocar', $config);
        }
    } finally {
        delete_option('carritoloop_pair_pending');
        delete_option('carritoloop_test');
        delete_option('carritoloop_config');
    }
    return get_option('carritoloop_config', null) === null;
}

function carritoloop_pair_maintain() {
    $pending = get_option('carritoloop_pair_pending', array());
    $config = get_option('carritoloop_config', array());
    $expired = $pending && $pending['until'] <= time();
    if (!$expired && (empty($config['paired_origin']) || $config['paired_check'] > time())) {
        return;
    }
    carritoloop_pair_locked(static function () {
        $pending = get_option('carritoloop_pair_pending', array());
        if ($pending && $pending['until'] <= time()) {
            delete_option('carritoloop_pair_pending');
        }
        $config = get_option('carritoloop_config', array());
        if (empty($config['paired_origin']) || $config['paired_check'] > time()) {
            return;
        }
        if (!carritoloop_pair_enabled() || $config['paired_origin'] !== carritoloop_pair_origin()) {
            // A changed domain cannot renew the old store. Explicit disconnect can retire it immediately.
            return;
        }
        $result = carritoloop_pair_control('renovar', $config);
        $config['paired_check'] = time() + ($result === 'ok' ? DAY_IN_SECONDS : HOUR_IN_SECONDS);
        $config['paired_warning'] = $result !== 'ok';
        if ($result === 'ok') {
            $config['paired_until'] = time() + 3 * DAY_IN_SECONDS;
        }
        update_option('carritoloop_config', $config, false);
    });
}
add_action('carritoloop_sweep', 'carritoloop_pair_maintain');

add_action('carritoloop_settings_notices', static function () {
    $config = get_option('carritoloop_config', array());
    if (empty($config['paired_origin']) || !current_user_can('manage_options')) {
        return;
    }
    if (!empty($config['paired_warning']) || $config['paired_until'] <= time() + DAY_IN_SECONDS ||
        !carritoloop_pair_enabled() || $config['paired_origin'] !== carritoloop_pair_origin()) {
        echo '<div class="notice notice-warning"><p>' . esc_html__('Carrito Loop could not confirm renewal or the connection is about to expire. Check the original store address and enable pairing. WordPress will retry hourly after a failed renewal. If the connection was revoked, reconnect from WooCommerce → Carrito Loop.', 'carrito-loop') . '</p></div>';
    }
});

function carritoloop_pair_form() {
    if (!current_user_can('manage_options')) {
        echo '<p>' . esc_html__('A WordPress administrator must approve this connection.', 'carrito-loop') . '</p>';
        return;
    }
    $stored = get_option('carritoloop_config', array());
    if (carritoloop_pair_enabled() && carritoloop_pair_services() && carritoloop_pair_origin() && (empty($stored['paired_origin']) || $stored['paired_origin'] === carritoloop_pair_origin())) {
        carritoloop_pair_notice();
        ?>
        <form id="carritoloop-pair-start" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="carritoloop_pair">
            <input type="hidden" name="carritoloop_state" value="">
            <input type="hidden" name="carritoloop_cuenta" value=""><input type="hidden" name="carritoloop_comercio" value="">
            <?php wp_nonce_field('carritoloop_pair'); ?>
            <p><strong><?php echo esc_html(carritoloop_pair_origin()); ?></strong> <span id="carritoloop-account"></span></p>
            <button id="carritoloop-pair-button" type="submit" class="button button-primary" data-approve="<?php echo esc_attr(__('Approve', 'carrito-loop')); ?>">
                <?php echo esc_html(empty($stored['paired_origin']) ? __('Connect to Carrito Loop', 'carrito-loop') : __('Reconnect and rotate key', 'carrito-loop')); ?>
            </button>
        </form>
        <form hidden id="carritoloop-pair-finish" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="carritoloop_pair_finish">
            <?php wp_nonce_field('carritoloop_pair_finish', '_wpnonce', false); ?>
            <input type="hidden" name="carritoloop_codigo"><input type="hidden" name="carritoloop_reto"><input type="hidden" name="carritoloop_retorno">
        </form>
        <?php
    } elseif (carritoloop_pair_enabled() && !carritoloop_pair_origin()) {
        echo '<p>' . esc_html__('One-click pairing requires WordPress and the store at the root of the same HTTPS domain. For a subdirectory installation, use the manual connection code.', 'carrito-loop') . '</p>';
    } elseif (carritoloop_pair_enabled()) {
        echo '<p>' . esc_html__('Use the original HTTPS store address or disconnect the previous store before connecting again.', 'carrito-loop') . '</p>';
    }
    if (!empty($stored['paired_origin'])) {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="carritoloop_pair_disconnect">
            <?php wp_nonce_field('carritoloop_pair_disconnect'); ?>
            <?php submit_button(__('Disconnect', 'carrito-loop'), 'secondary', 'disconnect', false); ?>
        </form>
        <?php
    }
}

add_action('admin_post_carritoloop_pair_disconnect', static function () {
    if (!carritoloop_pair_is_post() || !current_user_can('manage_options')) {
        carritoloop_pair_failure();
    }
    check_admin_referer('carritoloop_pair_disconnect');
    if (!carritoloop_pair_locked('carritoloop_pair_revoke', 12)) {
        carritoloop_pair_failure();
    }
    wp_safe_redirect(admin_url('admin.php?page=carrito-loop'));
    exit;
});

add_action('admin_post_carritoloop_pair', static function () {
    $origin = carritoloop_pair_origin();
    $services = carritoloop_pair_services();
    if (!carritoloop_pair_enabled() || !$services || !$origin || !carritoloop_pair_is_post() || !current_user_can('manage_options')) {
        carritoloop_pair_failure();
    }
    check_admin_referer('carritoloop_pair');
    $state = carritoloop_pair_field('state');
    $account = carritoloop_pair_field('cuenta');
    $shop = carritoloop_pair_field('comercio');
    if (($state !== '' || $account !== '' || $shop !== '') && (!carritoloop_pair_value($state) || !is_email($account)
        || strlen($account) > 320 || trim($shop) === '' || strlen($shop) > 1024)) {
        carritoloop_pair_failure();
    }
    $verifier = carritoloop_pair_random();
    $challenge = carritoloop_pair_hash($verifier);
    $return = carritoloop_pair_random();
    $saved = carritoloop_pair_locked(static function () use ($origin, $state, $account, $shop, $verifier, $challenge, $return) {
        $current = get_option('carritoloop_config', array());
        if (!empty($current['paired_origin']) && ($current['paired_origin'] !== $origin || $current['paired_api'] !== carritoloop_pair_services()['api'])) {
            return false;
        }
        return update_option('carritoloop_pair_pending', array('session' => carritoloop_pair_session(), 'until' => time() + 600,
            'domain' => $origin, 'state' => $state ?: null, 'account' => $account ?: null, 'shop' => $shop,
            'verifier' => $verifier, 'challenge' => $challenge, 'return_hash' => carritoloop_pair_hash($return)), false);
    });
    if (!$saved) {
        carritoloop_pair_failure();
    }
    $query = array('dominio' => $origin, 'reto' => $challenge, 'retorno' => $return);
    if ($state !== '') {
        $query['state'] = $state;
    }
    nocache_headers();
    header('Referrer-Policy: no-referrer');
    // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Fixed external HTTPS destination. Only fragment data varies.
    wp_redirect($services['web'] . '/panel/conexiones/woocommerce#' . http_build_query($query, '', '&', PHP_QUERY_RFC3986), 303);
    exit;
});

function carritoloop_pair_exchange($code, $challenge, $return) {
    $pending = carritoloop_pair_pending();
    if (!$pending || !hash_equals($pending['session'], carritoloop_pair_session())
        || !hash_equals($pending['challenge'], $challenge) || !hash_equals($pending['return_hash'], carritoloop_pair_hash($return))) {
        return false;
    }
    list($status, $data) = carritoloop_pair_post('canjear', array('codigo' => $code,
        'verificador' => $pending['verifier'], 'dominio' => $pending['domain']));
    $services = carritoloop_pair_services();
    if (!$services || $status !== 200 || !carritoloop_valid_config($data) || $data['url'] !== $services['receiver']) {
        return false;
    }
    $config = array_intersect_key($data, array_flip(array('url', 'clavePublica', 'secreto', 'texto', 'version')));
    $config['paired_origin'] = $pending['domain'];
    $config['paired_api'] = $services['api'];
    $config['paired_until'] = time() + 3 * DAY_IN_SECONDS;
    $config['paired_check'] = time() + DAY_IN_SECONDS;
    $config['linked_at'] = time();
    if (!update_option('carritoloop_config', $config, false)) {
        // If local persistence failed, retire the remote credential while it is still in memory.
        carritoloop_pair_control('revocar', $config);
        return false;
    }
    delete_option('carritoloop_pair_pending');
    delete_option('carritoloop_test');
    return $pending['state'] === null ? 'wordpress' : 'panel';
}

add_action('admin_post_carritoloop_pair_finish', static function () {
    if (!carritoloop_pair_enabled() || !carritoloop_pair_is_post() || !current_user_can('manage_options')) {
        carritoloop_pair_failure();
    }
    check_admin_referer('carritoloop_pair_finish');
    $code = carritoloop_pair_field('codigo');
    $challenge = carritoloop_pair_field('reto');
    $return = carritoloop_pair_field('retorno');
    if (!carritoloop_pair_value($code) || !carritoloop_pair_value($challenge) || !carritoloop_pair_value($return)) {
        carritoloop_pair_failure();
    }
    $next = carritoloop_pair_locked(static function () use ($code, $challenge, $return) {
        return carritoloop_pair_exchange($code, $challenge, $return);
    });
    if (!$next) {
        carritoloop_pair_failure();
    }
    nocache_headers();
    header('Referrer-Policy: no-referrer');
    if ($next === 'panel') {
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Fixed panel origin; no parameters or secrets.
        wp_redirect(carritoloop_pair_services()['web'] . '/panel/conexiones/woocommerce', 303);
    } else {
        wp_safe_redirect(admin_url('admin.php?page=carrito-loop'), 303);
    }
    exit;
});
