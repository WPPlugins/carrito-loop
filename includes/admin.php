<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/transport.php';
require_once __DIR__ . '/reconciliation.php';

add_action('admin_menu', static function () {
    $title = __('Carrito Loop', 'carrito-loop');
    $page = add_submenu_page('woocommerce', $title, $title, 'manage_options', 'carrito-loop', 'carritoloop_admin');
    add_action('admin_enqueue_scripts', static function ($hook) use ($page) {
        if ($page && $hook === $page) {
            if (carritoloop_pair_enabled()) {
                wp_enqueue_script('carritoloop-pair', plugins_url('assets/pairing.js', CARRITOLOOP_FILE), array(), CARRITOLOOP_VERSION, false);
            }
            wp_enqueue_style('carritoloop-admin', plugins_url('assets/admin.css', CARRITOLOOP_FILE), array(), '1.0');
        }
    });
});

function carritoloop_admin() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Access denied.', 'carrito-loop'));
    }
    $config = carritoloop_config();
    $message = '';
    if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
        && 'POST' === sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) {
        if (isset($_POST['resolve_erasure'])) {
            $id = is_string($_POST['resolve_erasure']) ? (int) $_POST['resolve_erasure'] : 0;
            $message = carritoloop_resolve_erasure($id, $config)
                ? __('Erasure request marked as resolved.', 'carrito-loop')
                : __('This request cannot be resolved. Check its current status.', 'carrito-loop');
        } else {
            check_admin_referer('carritoloop_settings');
            if (isset($_POST['test']) && $config) {
                $response = wp_safe_remote_request($config['url'] . '/permiso/' . $config['clavePublica'], array(
                    'method' => 'OPTIONS', 'headers' => array('Origin' => carritoloop_origin()), 'redirection' => 0, 'timeout' => 5));
                $code = wp_remote_retrieve_response_code($response);
                $message = $code === 204 && wp_remote_retrieve_header($response, 'access-control-allow-origin') === carritoloop_origin()
                    ? __('Carrito Loop recognized your public key and store URL. This test does not verify the signing secret or confirm cart delivery.', 'carrito-loop')
                    /* translators: %d: HTTP status code returned by the connection test. */
                    : sprintf(__('The connection could not be confirmed. Check your connection code and store URL in the dashboard. HTTP status: %d.', 'carrito-loop'), (int) $code);
                update_option('carritoloop_test', $message, false);
            } elseif (isset($_POST['save'])) {
                $new = null;
                if (isset($_POST['connection']) && is_string($_POST['connection'])) {
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- carritoloop_valid_config validates the decoded fields. Sanitizing the JSON would corrupt the signing secret.
                    $new = json_decode(wp_unslash($_POST['connection']), true);
                }
                $saved = false;
                // A pasted code may only deliver to the Carrito Loop receiver the consent text names.
                $services = carritoloop_pair_services();
                if (carritoloop_valid_config($new) && $services && $new['url'] === $services['receiver']) {
                    $manual = array_intersect_key($new, array_flip(array('url','clavePublica','secreto','texto','version')));
                    $origin = carritoloop_install_origin();
                    // Bind the code to the stored home. A cloned database keeps the old origin and does not send.
                    if ($origin !== '') {
                        $manual['manual_origin'] = $origin;
                        $previous = get_option('carritoloop_config', array());
                        $manual['linked_at'] = time();
                        if (is_array($previous) && !empty($previous['linked_at']) && !empty($previous['url']) && !empty($previous['clavePublica'])) {
                            $previous_link = carritoloop_destination($previous);
                            $next_link = carritoloop_destination($manual);
                            if (strlen($previous_link) === strlen($next_link) && hash_equals($previous_link, $next_link)) {
                                $manual['linked_at'] = (int) $previous['linked_at'];
                            }
                        }
                        $save = static function () use ($manual) {
                            if (!empty(get_option('carritoloop_config', array())['paired_origin'])) {
                                return false;
                            }
                            update_option('carritoloop_config', $manual, false);
                            delete_option('carritoloop_test');
                            delete_option('carritoloop_pair_pending');
                            return get_option('carritoloop_config', array()) === $manual;
                        };
                        $saved = carritoloop_pair_enabled() ? carritoloop_pair_locked($save) : $save();
                    }
                }
                $config = carritoloop_config();
                $message = $saved ? __('Connection saved.', 'carrito-loop') : __('Check the connection code and its consent text.', 'carrito-loop');
            }
        }
    }
    $test = get_option('carritoloop_test', '');
    $delivery = get_option('carritoloop_delivery', '');
    $revocation_error = get_option('carritoloop_revocation_error', '');
    global $wpdb;
    $pending = (int) carritoloop_pending_privacy_count();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current reconciliation backlog from the plugin queue.
    $reconcile = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE state=%s', carritoloop_table(), 'reconcile'));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count order notices that exhausted retries even after a later delivery succeeds.
    $blocked_orders = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE kind='pedidos' AND state='review'", carritoloop_table()));
    $legacy_erasures = get_option('carritoloop_foreign_erasures', null) !== null;
    $erasures = carritoloop_manual_candidates($config);
    ?>
    <div class="wrap carritoloop-admin">
        <header class="carritoloop-header">
            <img src="<?php echo esc_url(plugins_url('assets/icono.png', CARRITOLOOP_FILE)); ?>" width="48" height="48" alt="">
            <div>
                <h1><?php esc_html_e('Carrito Loop', 'carrito-loop'); ?></h1>
                <p><?php esc_html_e('Recover abandoned carts through WhatsApp', 'carrito-loop'); ?></p>
            </div>
        </header>
        <hr class="wp-header-end">
        <?php do_action('carritoloop_settings_notices'); ?>
        <?php if ($message && $message !== $test) : ?>
            <p class="carritoloop-feedback" role="status"><?php echo esc_html($message); ?></p>
        <?php endif; ?>
        <?php
        $stored = get_option('carritoloop_config', array());
        if (!$config && is_array($stored) && !empty($stored['url']) && empty($stored['paired_origin'])) : ?>
            <div class="notice notice-warning"><p><?php esc_html_e('Carrito Loop is not sending customer data because this store address does not match the saved connection. Save the connection code again only if this is the store that should use it.', 'carrito-loop'); ?></p></div>
        <?php endif; ?>
        <section class="carritoloop-card">
            <div class="carritoloop-status-heading">
                <h2><?php esc_html_e('Connection status', 'carrito-loop'); ?></h2>
                <strong class="carritoloop-badge <?php echo $config ? 'carritoloop-connected' : ''; ?>">
                    <?php echo esc_html($config ? __('Connected', 'carrito-loop') : __('Not connected', 'carrito-loop')); ?>
                </strong>
            </div>
            <dl class="carritoloop-results">
                <dt><?php esc_html_e('Last connection test', 'carrito-loop'); ?></dt>
                <dd><?php echo esc_html($test ?: __('No connection test has been run yet.', 'carrito-loop')); ?></dd>
                <dt><?php esc_html_e('Last delivery from the store', 'carrito-loop'); ?></dt>
                <dd><?php echo esc_html(carritoloop_admin_delivery_text($delivery)); ?></dd>
            </dl>
        </section>
        <?php if ($pending || $reconcile || $revocation_error || $blocked_orders || $erasures || $legacy_erasures) : ?>
            <section class="carritoloop-card carritoloop-warning">
                <h2><?php esc_html_e('Requests that need attention', 'carrito-loop'); ?></h2>
                <?php if ($pending) : ?>
                    <p><?php
                    /* translators: %d: number of pending requests. */
                    echo esc_html(sprintf(__('Unconfirmed WhatsApp opt-outs or erasure requests: %d. These requests are still queued. Check the original destination, the key, the consent text and the WooCommerce scheduled actions.', 'carrito-loop'), $pending));
                    ?></p>
                <?php endif; ?>
                <?php if ($reconcile) : ?>
                    <p><?php
                    /* translators: %d: number of withdrawals awaiting reconciliation. */
                    echo esc_html(sprintf(__('Consent withdrawals awaiting reconciliation: %d. Check the URL, public key and signing secret for the original store. The plugin retries these requests when you save the connection and every six hours.', 'carrito-loop'), $reconcile));
                    ?></p>
                <?php endif; ?>
                <?php if ($blocked_orders) : ?>
                    <p><?php
                    /* translators: %d: number of orders whose delivery requires investigation. */
                    echo esc_html(sprintf(__('Order notices awaiting manual review: %d. Automatic delivery stopped after eight or more attempts and a permanent HTTP rejection. Check your connection and contact support to stop any outstanding reminders.', 'carrito-loop'), $blocked_orders));
                    ?></p>
                <?php endif; ?>
                <?php if ($legacy_erasures) : ?>
                    <p><?php echo esc_html__('Legacy erasure requests have not been migrated. Contact support at soporte@carritoloop.com.', 'carrito-loop'); ?></p>
                <?php endif; ?>
                <?php if ($erasures) : ?>
                    <h3><?php echo esc_html__('Erasure requests awaiting reconciliation', 'carrito-loop'); ?></h3>
                    <p><?php echo esc_html__('Contact soporte@carritoloop.com when you receive the request. Mark a manual case as resolved once support confirms the outcome for all affected orders and carts.', 'carrito-loop'); ?></p>
                    <table class="widefat striped">
                        <thead><tr><th><?php echo esc_html__('Date (UTC)', 'carrito-loop'); ?></th><th><?php echo esc_html__('Order or cart', 'carrito-loop'); ?></th><th><?php echo esc_html__('Destination', 'carrito-loop'); ?></th><th><?php echo esc_html__('Action', 'carrito-loop'); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($erasures as $row) :
                            $summary = carritoloop_erasure_summary($row);
                            $dest = $row->destination === 'sin_vinculo' ? __('No connection', 'carrito-loop')
                                : (preg_match('/^[0-9a-f]{64}$/D', $row->destination) ? substr($row->destination, 0, 12) : __('Unknown', 'carrito-loop'));
                            ?>
                            <tr><td><?php echo esc_html($summary['created'] ? gmdate('Y-m-d H:i', $summary['created']) : __('Unknown date', 'carrito-loop')); ?></td>
                                <td><?php echo esc_html($summary['pedidos'] ? implode(', ', $summary['pedidos']) : sprintf(
                                    /* translators: %s: case reference to share with Carrito Loop support. */
                                    __('No order · case %s', 'carrito-loop'),
                                    carritoloop_case_reference($row->cart)
                                )); ?>
                                    <?php if (!$summary['pedidos'] && $summary['carritos']) :
                                        $prefixes = array_map(static function ($cart) { return substr($cart, 0, 8) . '…'; }, $summary['carritos']);
                                        /* translators: %s: abbreviated cart IDs. */
                                        echo esc_html(sprintf(__('Carts: %s', 'carrito-loop'), implode(', ', $prefixes)));
                                    endif; ?></td>
                                <td><?php echo esc_html($dest); ?></td><td>
                                <?php if ($summary['created'] <= time() - 2 * DAY_IN_SECONDS) : ?>
                                    <div class="notice notice-error inline"><p><strong><?php echo esc_html__('Urgent. Contact soporte@carritoloop.com to verify the request and erase the data on the server.', 'carrito-loop'); ?></strong></p></div>
                                <?php endif; ?>
                                <?php if ($row->state === 'requiere_conciliacion') : ?>
                                <form method="post">
                                    <?php wp_nonce_field('carritoloop_resolve_' . $row->id . '_' . $row->cart); ?>
                                    <button type="submit" class="button" name="resolve_erasure" value="<?php echo esc_attr($row->id); ?>"><?php echo esc_html__('Mark as resolved', 'carrito-loop'); ?></button>
                                </form>
                                <?php elseif ($row->state === 'pending') : ?>
                                    <?php echo esc_html__('Waiting for the previous connection to be restored.', 'carrito-loop'); ?>
                                <?php else : ?>
                                    <?php echo esc_html__('Awaiting review.', 'carrito-loop'); ?>
                                <?php endif; ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <?php if ($revocation_error) : ?>
                    <p><?php echo esc_html($revocation_error); ?></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <section class="carritoloop-card">
            <?php if (carritoloop_pair_enabled() || !empty(get_option('carritoloop_config', array())['paired_origin'])) {
                carritoloop_pair_form();
            } ?>
            <?php if ($config) : ?>
                <h2><?php esc_html_e('How Carrito Loop works in your store', 'carrito-loop'); ?></h2>
                <ul class="carritoloop-features">
                    <li><?php esc_html_e('Records the cart when a shopper reaches checkout.', 'carrito-loop'); ?></li>
                    <li><?php esc_html_e('Displays an unchecked box so shoppers can choose to receive WhatsApp messages.', 'carrito-loop'); ?></li>
                    <li><?php esc_html_e('Notifies Carrito Loop when an order is paid so follow-up messages stop.', 'carrito-loop'); ?></li>
                </ul>
                <form method="post" class="carritoloop-actions">
                    <?php wp_nonce_field('carritoloop_settings'); ?>
                    <?php submit_button(__('Test connection', 'carrito-loop'), 'primary', 'test', false); ?>
                    <a class="button" href="<?php echo esc_url('https://carritoloop.com/panel'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open my dashboard', 'carrito-loop'); ?></a>
                </form>
                <?php if (empty($config['paired_origin'])) : ?>
                <details class="carritoloop-details">
                    <summary><?php echo esc_html(carritoloop_pair_enabled() ? __('Advanced', 'carrito-loop') : __('Change connection code', 'carrito-loop')); ?></summary>
                    <?php carritoloop_admin_code_form(); ?>
                </details>
                <?php endif; ?>
            <?php elseif (empty(get_option('carritoloop_config', array())['paired_origin'])) : ?>
                <?php if (carritoloop_pair_enabled()) : ?><details class="carritoloop-details"><summary><?php esc_html_e('Advanced', 'carrito-loop'); ?></summary><?php endif; ?>
                <h2><?php esc_html_e('Connect your store', 'carrito-loop'); ?></h2>
                <ol class="carritoloop-steps">
                    <li><a href="<?php echo esc_url('https://carritoloop.com/panel'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open your Carrito Loop dashboard', 'carrito-loop'); ?></a></li>
                    <li><?php esc_html_e('Copy your connection code from Connections → WooCommerce', 'carrito-loop'); ?></li>
                    <li><?php esc_html_e('Paste the code here and save it', 'carrito-loop'); ?>
                        <?php carritoloop_admin_code_form(); ?>
                    </li>
                </ol>
                <a href="<?php echo esc_url('https://carritoloop.com/#planes'); ?>"><?php esc_html_e('Need an account? View plans', 'carrito-loop'); ?></a>
                <?php if (carritoloop_pair_enabled()) : ?></details><?php endif; ?>
            <?php endif; ?>
        </section>
        <footer class="carritoloop-footer">
            <span><?php esc_html_e('Help:', 'carrito-loop'); ?> <a href="<?php echo esc_url('mailto:cs@carritoloop.com'); ?>"><?php esc_html_e('cs@carritoloop.com', 'carrito-loop'); ?></a></span>
            <a href="<?php echo esc_url('https://carritoloop.com/privacidad'); ?>"><?php esc_html_e('Privacy policy', 'carrito-loop'); ?></a>
        </footer>
    </div>
    <?php
}

function carritoloop_admin_code_form() {
    ?>
    <form method="post" class="carritoloop-code">
        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('carritoloop_settings')); ?>">
        <p><?php esc_html_e('Saving your code authorizes this store to send cart contents, checkout email addresses, WhatsApp consent and phone numbers, order and stock updates, and erasure requests to Carrito Loop (MUSSO CANTERO S.R.L.). The service requires a paid account.', 'carrito-loop'); ?>
            <a href="<?php echo esc_url('https://carritoloop.com/terminos'); ?>"><?php esc_html_e('Terms of service', 'carrito-loop'); ?></a> ·
            <a href="<?php echo esc_url('https://carritoloop.com/privacidad'); ?>"><?php esc_html_e('Privacy policy', 'carrito-loop'); ?></a>
        </p>
        <label for="connection"><?php esc_html_e('Connection code', 'carrito-loop'); ?></label>
        <div class="carritoloop-actions">
            <input type="password" autocomplete="new-password" id="connection" name="connection">
            <?php submit_button(__('Save code', 'carrito-loop'), 'primary', 'save', false); ?>
        </div>
    </form>
    <?php
}

function carritoloop_admin_delivery_text($delivery) {
    if (!$delivery) {
        return __('No deliveries have been recorded yet.', 'carrito-loop');
    }
    // Delivery history is stored as localized text. Keep the original details for support.
    if (!preg_match('/\bHTTP (\d+)\b/', $delivery, $match)) {
        return $delivery;
    }
    $summary = (int) $match[1] === 204
        ? __('Carrito Loop confirmed receipt of the data.', 'carrito-loop')
        : __('The store sent data but did not receive confirmation.', 'carrito-loop');
    return $summary . ' ' . $delivery;
}

function carritoloop_valid_config($c) {
    if (!is_array($c)) {
        return false;
    }
    foreach (array('url','clavePublica','secreto','texto','version') as $field) {
        if (!isset($c[$field]) || !is_string($c[$field]) || trim($c[$field]) === '') {
            return false;
        }
    }
    $url = wp_parse_url($c['url']);
    return $url && isset($url['scheme'], $url['host']) && $url['scheme'] === 'https'
        && !array_diff(array_keys($url), array('scheme','host','port'))
        && filter_var($c['url'], FILTER_VALIDATE_URL)
        && preg_match('/^[A-Za-z0-9_-]{16,200}$/D', $c['clavePublica'])
        && strlen($c['secreto']) <= 1024 && strlen($c['texto']) <= 2000 && strlen($c['version']) <= 100
        && $c['texto'] === sanitize_text_field($c['texto']) && $c['version'] === sanitize_text_field($c['version']);
}
