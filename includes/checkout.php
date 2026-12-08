<?php
if (!defined('ABSPATH')) {
    exit;
}

// Links issued before 0.6.1 deliberately expire. Each site keeps its own signing key.
function carritoloop_checkout_key() {
    $key = get_option('carritoloop_checkout_key', false);
    if ($key === false) {
        // Serialize first use across checkout requests and reread inside the site lock.
        $key = carritoloop_pair_locked(static function () {
            wp_cache_delete('carritoloop_checkout_key', 'options');
            $stored = get_option('carritoloop_checkout_key', false);
            if ($stored !== false) {
                return $stored;
            }
            $new = bin2hex(random_bytes(32));
            return add_option('carritoloop_checkout_key', $new, '', false) ? $new : false;
        }, 3);
    }
    return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) ? $key : false;
}

function carritoloop_capture_signature($cart, $key) {
    return hash_hmac('sha256', 'capture.' . $cart['id'] . '.' . $cart['nonce'], $key);
}

function carritoloop_session_cart() {
    $session = WC()->session;
    $cart = $session->get('carritoloop_cart');
    $destination = carritoloop_destination(carritoloop_config());
    if (!$cart || ($cart['destination'] ?? '') !== $destination) {
        $session->__unset('carritoloop_bound');
        $cart = array('destination' => $destination, 'id' => wp_generate_uuid4(), 'created' => gmdate('c'), 'nonce' => wp_generate_password(48, false));
        $session->set('carritoloop_cart', $cart);
        if (!$session->has_session() && !headers_sent()) {
            $session->set_customer_session_cookie(true);
        }
    }
    return $cart;
}

// Una entrega diferida conserva una cota temporal firmada anterior al toque del comprador.
function carritoloop_touch_witness($cart, $key) {
    $time = (string) (int) floor(microtime(true) * 1000);
    $mac = hash_hmac('sha256', 'touch.' . $cart['id'] . '.' . $cart['nonce'] . '.' . $time, $key);
    return $time . '.' . $mac;
}

function carritoloop_touch_since($cart, $key, $witness) {
    if (!preg_match('/^(\d{13})\.([0-9a-f]{64})$/D', $witness, $parts)) {
        return 0;
    }
    $mac = hash_hmac('sha256', 'touch.' . $cart['id'] . '.' . $cart['nonce'] . '.' . $parts[1], $key);
    return hash_equals($mac, $parts[2]) ? (int) $parts[1] : 0;
}

add_action('wp_enqueue_scripts', static function () {
    $config = carritoloop_config();
    if (!$config || !function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url() || !WC()->cart || WC()->cart->is_empty()) {
        return;
    }
    $key = carritoloop_checkout_key();
    if (!$key) {
        return;
    }
    $cart = carritoloop_session_cart();
    wp_enqueue_script('carritoloop-checkout', plugins_url('assets/checkout.js', CARRITOLOOP_FILE), array(), CARRITOLOOP_VERSION, true);
    $settings = array('url' => WC_AJAX::get_endpoint('carritoloop_capture'),
        'nonce' => wp_create_nonce('carritoloop_capture'), 'session' => carritoloop_capture_signature($cart, $key), 'text' => $config['texto'],
        'testigo' => carritoloop_touch_witness($cart, $key), 'serverTime' => (int) floor(microtime(true) * 1000), 'lastStamp' => (int) WC()->session->get('carritoloop_stamp', 0),
        'version' => $config['version'], 'error' => __('We could not save your preference. Please try again.', 'carrito-loop'));
    wp_add_inline_script('carritoloop-checkout', 'window.carritoloopCheckout = ' . wp_json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS) . ';', 'before');
});

function carritoloop_short_text($text, $limit, &$trimmed) {
    if (strlen($text) <= $limit) {
        return $text;
    }
    $trimmed = true;
    $prefix = substr($text, 0, $limit);
    while ($prefix !== '' && !preg_match('//u', $prefix)) {
        $prefix = substr($prefix, 0, -1);
    }
    return $prefix;
}

function carritoloop_products(&$trimmed) {
    $products = array();
    foreach (WC()->cart->get_cart() as $line) {
        if (count($products) === 50) {
            $trimmed = true;
            break;
        }
        $product = $line['data'];
        $variation = array();
        foreach ($line['variation'] as $key => $value) {
            if (count($variation) === 12) {
                $trimmed = true;
                break;
            }
            $variation[carritoloop_short_text($key, 96, $trimmed)] = carritoloop_short_text(wc_clean($value), 160, $trimmed);
        }
        $image = wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_thumbnail');
        if ($image && strlen($image) > 2048) {
            $image = null;
            $trimmed = true;
        }
        $products[] = array('productoId' => (string) $line['product_id'],
            'varianteId' => $line['variation_id'] ? (string) $line['variation_id'] : null,
            'variacion' => (object) $variation,
            'nombre' => carritoloop_short_text(wp_strip_all_tags($product->get_name()), 240, $trimmed), 'cantidad' => (int) $line['quantity'],
            'precio' => (float) wc_get_price_to_display($product),
            'imagen' => $image ?: null);
    }
    return $products;
}

add_action('wc_ajax_carritoloop_capture', 'carritoloop_capture');
function carritoloop_capture() {
    // Guest checkout: the WP nonce and a site HMAC bound to this Woo cart authorize capture.
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_send_json_error(null, 405);
    }
    check_ajax_referer('carritoloop_capture', 'nonce');
    $input = array();
    foreach (array('session', 'actionType', 'text', 'version', 'stamp', 'testigo', 'hasPhone') as $key) {
        $input[$key] = '';
        if (isset($_POST[$key]) && !is_string($_POST[$key])) {
            wp_send_json_error(null, 400);
        }
        if (isset($_POST[$key])) {
            $input[$key] = sanitize_text_field(wp_unslash($_POST[$key]));
            // Reject altered evidence or credentials instead of signing a normalized value.
            if ($_POST[$key] !== wp_slash($input[$key])) {
                $status = in_array($key, array('text', 'version'), true) ? 409 : 400;
                wp_send_json_error(null, $key === 'session' ? 403 : $status);
            }
        }
    }
    $config = carritoloop_config();
    $cart = WC()->session->get('carritoloop_cart');
    if (!$config || !$cart || $cart['destination'] !== carritoloop_destination($config)) {
        wp_send_json_error(null, 403);
    }
    $key = carritoloop_checkout_key();
    if (!$key) {
        wp_send_json_error(null, 503);
    }
    if (!hash_equals(carritoloop_capture_signature($cart, $key), $input['session'])) {
        wp_send_json_error(null, 403);
    }
    if ($input['actionType'] !== 'revocado' && ($config['version'] !== $input['version'] || $config['texto'] !== $input['text'])) {
        wp_send_json_error(null, 409);
    }
    $email = '';
    if (isset($_POST['email']) && is_string($_POST['email']) && is_email(wp_unslash($_POST['email']))) {
        $email = sanitize_email(wp_unslash($_POST['email']));
    }
    $action = $input['actionType'];
    $phone = '';
    if (isset($_POST['phone']) && is_string($_POST['phone']) && '' !== $_POST['phone']) {
        // Preserve the exact validated number: its formatting is part of the consent signature.
        $phone = filter_var(wp_unslash($_POST['phone']), FILTER_VALIDATE_REGEXP, array(
            'options' => array('regexp' => '/^[+()0-9.\s-]{5,100}$/Du'),
        ));
        if (false === $phone || strlen(preg_replace('/\D/', '', $phone)) < 6) {
            wp_send_json_error(null, 400);
        }
    }
    if (WC()->cart->is_empty() && $action !== 'revocado') {
        wp_send_json_success(array('testigo' => carritoloop_touch_witness($cart, $key)));
    }
    $bound = WC()->session->get('carritoloop_bound', '');
    $binding = $phone === '' ? '' : hash_hmac('sha256', $phone, $cart['nonce']);
    if ($action !== '') {
        if (!$phone || !in_array($action, array('otorgado','revocado'), true) || !preg_match('/^\d{13}$/D', $input['stamp'])) {
            wp_send_json_error(null, 400);
        }
        $verified = (bool) apply_filters('carritoloop_phone_verified', false, $phone, get_current_user_id());
        if ($action === 'revocado') {
            $config['texto'] = $input['text'];
            $config['version'] = $input['version'];
        }
        $last_stamp = (int) WC()->session->get('carritoloop_stamp', 0);
        // La marca identifica al toque incluso si el navegador repite la solicitud.
        $stamp = (int) $input['stamp'];
        $permission = carritoloop_permission($phone, $action, $config, $cart['id'], $stamp, $verified);
        if ($action === 'otorgado') {
            $permission['evento']['recibidoOrigen'] = carritoloop_touch_since($cart, $key, $input['testigo']);
        }
        $grant = carritoloop_enqueue('permiso', $cart['id'], $email, $permission, $config);
        if (!$grant) {
            wp_send_json_error(null, 503);
        }
        $bound = $action === 'otorgado' ? $binding : '';
        WC()->session->set('carritoloop_stamp', max($last_stamp, $stamp));
        WC()->session->set('carritoloop_bound', $bound);
        WC()->session->set('carritoloop_grant', $action === 'otorgado' ? $grant : null);
    }
    $allowed = $bound && hash_equals($bound, $binding) && $action !== 'revocado';
    if (!WC()->cart->is_empty() && ($email || $phone || $input['hasPhone'] === '1' || $action === 'revocado')) {
        WC()->cart->calculate_totals();
        $expires = time() + WEEK_IN_SECONDS;
        $token = carritoloop_token($cart['id'], $expires, $key);
        $trimmed = false;
        $snapshot = array('eventoId' => wp_generate_uuid4(), 'externoId' => $cart['id'], 'creadoEn' => $cart['created'],
            'actualizadoEn' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'), 'telefono' => $allowed ? $phone : null,
            'email' => $email ?: null, 'nombre' => null, 'total' => (float) WC()->cart->get_total('edit'),
            'moneda' => get_woocommerce_currency(), 'productos' => carritoloop_products($trimmed), 'aceptaMarketingSegunPlataforma' => null,
            'urlRecuperacion' => add_query_arg('carritoloop_restore', $token, home_url('/')));
        $snapshot['recortada'] = $trimmed;
        while (strlen(carritoloop_json($snapshot)) > 65536 && count($snapshot['productos']) > 1) {
            array_pop($snapshot['productos']);
            $snapshot['recortada'] = true;
        }
        if (strlen(carritoloop_json($snapshot)) > 65536) {
            wp_send_json_error(null, 400);
        }
        if (!carritoloop_enqueue('carritos', $cart['id'], $email, $snapshot, $config, $allowed ? WC()->session->get('carritoloop_grant') : null)) {
            wp_send_json_error(null, 503);
        }
    }
    wp_send_json_success(array('testigo' => carritoloop_touch_witness($cart, $key)));
}

function carritoloop_restore_snapshot($id, $key, $version = null) {
    global $wpdb;
    $config = carritoloop_config();
    if (!$config) {
        return false;
    }
    $table = carritoloop_table();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current eligibility on both preview and confirmation.
    $body = $wpdb->get_var($wpdb->prepare("SELECT payload FROM %i
        WHERE cart=%s AND kind='carritos' AND expires>%d AND destination=%s
        AND NOT EXISTS (SELECT 1 FROM %i WHERE cart=%s AND kind='pedidos')
        ORDER BY id DESC LIMIT 1", $table, $id, time(), carritoloop_destination($config), $table, $id));
    $snapshot = json_decode((string) $body, true);
    if (empty($snapshot['productos']) || !is_array($snapshot['productos']) || !is_string($snapshot['creadoEn'] ?? null)) {
        return false;
    }
    foreach ($snapshot['productos'] as $item) {
        if (!is_string($item['nombre'] ?? null) || !is_numeric($item['precio'] ?? null)
            || empty($item['productoId']) || !is_numeric($item['productoId'])
            || !is_int($item['cantidad'] ?? null) || $item['cantidad'] < 1 || !is_array($item['variacion'] ?? null)) {
            return false;
        }
    }
    if ($version !== null && !hash_equals(carritoloop_restore_version($snapshot, $key), $version)) {
        return false;
    }
    return $snapshot;
}

function carritoloop_restore_version($snapshot, $key) {
    return hash_hmac('sha256', carritoloop_json($snapshot), $key);
}

function carritoloop_restore_confirmation($snapshot, $token, $action, $version) {
    $title = __('Restore your cart', 'carrito-loop');
    ?>
    <!doctype html>
    <html <?php language_attributes(); ?>>
    <head><meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?php echo esc_html($title); ?></title></head>
    <body><main>
        <h1><?php echo esc_html($title); ?></h1>
        <ul>
        <?php foreach ($snapshot['productos'] as $item) : ?>
            <li><?php echo esc_html($item['nombre']); ?> × <?php echo esc_html($item['cantidad']); ?> · <?php echo wp_kses_post(wc_price($item['precio'], array('currency' => $snapshot['moneda'] ?? ''))); ?></li>
        <?php endforeach; ?>
        </ul>
        <?php if (!WC()->cart->is_empty() || WC()->cart->get_applied_coupons()) : ?>
            <p><?php echo esc_html__('If you confirm, the products in your current cart will be replaced and its coupons removed.', 'carrito-loop'); ?></p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(home_url('/')); ?>">
            <input type="hidden" name="carritoloop_restore" value="<?php echo esc_attr($token); ?>">
            <input type="hidden" name="carritoloop_confirm" value="1">
            <input type="hidden" name="carritoloop_version" value="<?php echo esc_attr($version); ?>">
            <?php wp_nonce_field($action, 'carritoloop_restore_nonce', false); ?>
            <button type="submit"><?php echo esc_html__('Restore cart', 'carrito-loop'); ?></button>
        </form>
        <a href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>"><?php echo esc_html__('Cancel and return to the shop', 'carrito-loop'); ?></a>
    </main></body></html>
    <?php
}

function carritoloop_restore_apply($id, $snapshot) {
    $cart = WC()->cart;
    $previous = $cart->get_cart();
    $coupons = $cart->get_applied_coupons();
    $user_id = get_current_user_id();
    $persistent = array();
    if ($user_id) {
        // WooCommerce uses the blog suffix even on single-site installs.
        $keys = array('_woocommerce_persistent_cart_' . get_current_blog_id());
        if (!is_multisite()) {
            $keys[] = '_woocommerce_persistent_cart';
        }
        foreach ($keys as $meta_key) {
            $persistent[$meta_key] = get_user_meta($user_id, $meta_key, false);
        }
    }
    $next_secret = bin2hex(random_bytes(16));
    try {
        $cart->set_cart_contents(array());
        foreach ($snapshot['productos'] as $item) {
            if (!$cart->add_to_cart((int) $item['productoId'], $item['cantidad'], (int) ($item['varianteId'] ?? 0), $item['variacion'])) {
                throw new RuntimeException();
            }
        }
        $cart->remove_coupons();
        $cart->calculate_totals();
    } catch (Throwable $exception) {
        $cart->set_cart_contents($previous);
        $cart->set_applied_coupons($coupons);
        $cart->calculate_totals();
        foreach ($persistent as $meta_key => $values) {
            if ($values) {
                update_user_meta($user_id, $meta_key, wp_slash($values[0]));
            } else {
                delete_user_meta($user_id, $meta_key);
            }
        }
        return false;
    }
    $session = carritoloop_session_cart();
    $session['id'] = $id;
    $session['created'] = $snapshot['creadoEn'];
    WC()->session->set('carritoloop_cart', $session);
    WC()->session->__unset('carritoloop_bound');
    WC()->session->set('carritoloop_restore_secret', $next_secret);
    if (!empty($snapshot['recortada'])) {
        wc_add_notice(__('We restored the saved part of your cart. Check the products and variations before placing your order.', 'carrito-loop'), 'notice');
    }
    return true;
}

function carritoloop_restore_request($send_header = 'header') {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signed GET only displays a confirmation form.
    if ($method === 'GET' && isset($_GET['carritoloop_restore'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A guest may open this link before a session exists.
        $token = is_string($_GET['carritoloop_restore']) ? sanitize_text_field(wp_unslash($_GET['carritoloop_restore'])) : '';
    } elseif ($method === 'POST' && (isset($_POST['carritoloop_restore']) || isset($_POST['carritoloop_confirm']))) {
        $token = isset($_POST['carritoloop_restore']) && is_string($_POST['carritoloop_restore']) ? sanitize_text_field(wp_unslash($_POST['carritoloop_restore'])) : '';
    } else {
        return false;
    }
    nocache_headers();
    $send_header('Referrer-Policy: no-referrer');
    if (!function_exists('WC') || !WC()->cart || !WC()->session) {
        return false;
    }
    $key = carritoloop_checkout_key();
    $id = $key ? carritoloop_token_id($token, $key, time()) : false;
    $session = WC()->session;
    $customer_id = is_callable(array($session, 'get_customer_id')) ? $session->get_customer_id() : null;
    $version = null;
    if ($method === 'POST') {
        $version = isset($_POST['carritoloop_version']) && is_string($_POST['carritoloop_version']) ? sanitize_text_field(wp_unslash($_POST['carritoloop_version'])) : '';
    }
    $snapshot = $id && is_string($customer_id) && $customer_id !== '' ? carritoloop_restore_snapshot($id, $key, $version) : false;
    $secret = $session->get('carritoloop_restore_secret');
    if ($snapshot && $method === 'GET') {
        if (!$secret) {
            $secret = bin2hex(random_bytes(16));
            $session->set('carritoloop_restore_secret', $secret);
        }
        if (!$session->has_session()) {
            $session->set_customer_session_cookie(true);
        }
        send_frame_options_header();
        carritoloop_restore_confirmation($snapshot, $token, 'carritoloop_restore_' . $id . '_' . $secret . '_' . $customer_id, carritoloop_restore_version($snapshot, $key));
        return true;
    }
    $confirmed = isset($_POST['carritoloop_confirm']) && is_string($_POST['carritoloop_confirm']) ? sanitize_text_field(wp_unslash($_POST['carritoloop_confirm'])) : '';
    $nonce = isset($_POST['carritoloop_restore_nonce']) && is_string($_POST['carritoloop_restore_nonce']) ? sanitize_text_field(wp_unslash($_POST['carritoloop_restore_nonce'])) : '';
    if (!$snapshot || $method !== 'POST' || $confirmed !== '1' || !$secret
        || !wp_verify_nonce($nonce, 'carritoloop_restore_' . $id . '_' . $secret . '_' . $customer_id)
        || !carritoloop_restore_apply($id, $snapshot)) {
        wc_add_notice(__('This link has expired or the cart can no longer be restored.', 'carrito-loop'), 'error');
    }
    wp_safe_redirect(wc_get_checkout_url());
    return true;
}

function carritoloop_restore_redirect() {
    if (carritoloop_restore_request()) {
        exit;
    }
}
add_action('template_redirect', 'carritoloop_restore_redirect');
