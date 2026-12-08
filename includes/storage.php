<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/privacy-hold.php';
require_once __DIR__ . '/reconciliation.php';

function carritoloop_table() {
    global $wpdb;
    return $wpdb->prefix . 'carritoloop_events';
}

function carritoloop_install() {
    global $wpdb;
    if (!function_exists('dbDelta')) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }
    $table = carritoloop_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta($wpdb->prepare('CREATE TABLE %i', $table) . " (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        cart varchar(64) NOT NULL,
        grant_id bigint unsigned DEFAULT NULL,
        kind varchar(16) NOT NULL,
        destination char(64) NOT NULL,
        email varchar(254) NOT NULL DEFAULT '',
        payload longtext NOT NULL,
        state varchar(32) NOT NULL,
        attempts int unsigned NOT NULL DEFAULT 0,
        due bigint unsigned NOT NULL,
        expires bigint unsigned NOT NULL,
        PRIMARY KEY  (id),
        KEY stream (cart,kind,id),
        KEY delivery (state,due),
        KEY expiry (expires),
        KEY contact (email(120))
    ) ENGINE=InnoDB $charset;");
    $state_type = $wpdb->get_var($wpdb->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='state'", $table));
    if ($state_type !== 'varchar(32)' || !carritoloop_restore_privacy_hold($table) || !carritoloop_import_erasures()) {
        // Retry on plugins_loaded even after an interrupted activation.
        delete_option('carritoloop_queue_version');
        add_action('carritoloop_settings_notices', static function () {
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not restore pending privacy notices. Check the WordPress database and retry.', 'carrito-loop') . '</p></div>';
        });
        return;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the installed schema before upgrading the event table.
    if ($wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i WHERE Field = %s', $table, 'grant_id')) && (int) get_option('carritoloop_queue_version', 0) < 4) {
        update_option('carritoloop_queue_version', 4, false);
    }
}

add_action('plugins_loaded', static function () {
    if ((int) get_option('carritoloop_queue_version', 0) < 4) {
        carritoloop_install();
    }
});

function carritoloop_enqueue($kind, $cart, $email, $payload, $config, $grant = null) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Persist each event before scheduling delivery.
    $ok = $wpdb->insert(carritoloop_table(), array('kind' => $kind, 'cart' => $cart, 'grant_id' => $grant,
        'email' => $email, 'destination' => carritoloop_destination($config), 'payload' => carritoloop_json($payload),
        'state' => 'pending', 'due' => time(), 'expires' => time() + WEEK_IN_SECONDS));
    if (!$ok && $kind === 'permiso' && $payload['evento']['accion'] === 'revocado') {
        update_option('carritoloop_revocation_error', __('Could not queue a consent withdrawal. Check the WordPress database and the store’s opt-out requests.', 'carrito-loop'), false);
    }
    $id = $ok ? (int) $wpdb->insert_id : false;
    if ($id && function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('carritoloop_deliver', array($id), 'carrito-loop');
    }
    return $id;
}

add_action('action_scheduler_init', static function () {
    if (!as_has_scheduled_action('carritoloop_sweep', array(), 'carrito-loop')) {
        as_schedule_recurring_action(time() + 60, 300, 'carritoloop_sweep', array(), 'carrito-loop', true);
    }
});

function carritoloop_pending_privacy_count() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall and the dashboard need the current number of outstanding privacy notices.
    return $wpdb->get_var($wpdb->prepare(
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CARRITOLOOP_PENDING_PRIVACY_SQL is a fixed plugin constant (no user input) whose only value goes through its own %s placeholder.
        "SELECT COUNT(*) FROM %i WHERE kind<>'conciliacion' AND " . CARRITOLOOP_PENDING_PRIVACY_SQL, carritoloop_table(), CARRITOLOOP_REVOKED_MARKER
    ));
}

function carritoloop_same_capture_endpoint($old, $new) {
    if (empty($old['secreto']) || empty($new['secreto']) || !hash_equals($old['secreto'], $new['secreto'])) {
        return false;
    }
    $from = wp_parse_url($old['url']);
    $to = wp_parse_url($new['url']);
    return $from && $to && $from['scheme'] === 'https' && $to['scheme'] === 'https'
        && strcasecmp($from['host'], $to['host']) === 0 && ($from['port'] ?? 443) === ($to['port'] ?? 443);
}

// Corregir una clave pública requiere continuidad de tienda (secreto) y de origen HTTPS.
add_action('update_option_carritoloop_config', static function ($old, $new) {
    global $wpdb;
    if (empty($new['url']) || empty($new['clavePublica'])) {
        return;
    }
    $table = carritoloop_table();
    $destination = carritoloop_destination($new);
    if (carritoloop_same_capture_endpoint($old, $new) && carritoloop_destination($old) !== $destination) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retarget reconciled withdrawals only when the merchant corrects the same connection.
        $wpdb->query($wpdb->prepare("UPDATE %i SET destination=%s WHERE state='reconcile'
            AND kind='permiso' AND destination=%s", $table, $destination, carritoloop_destination($old)));
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Wake current reconciliation jobs after the connection changes.
    $wpdb->query($wpdb->prepare("UPDATE %i SET due=0 WHERE state='reconcile' AND destination=%s", $table, $destination));
    if (function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('carritoloop_sweep', array(), 'carrito-loop');
    }
}, 10, 2);

add_action('carritoloop_sweep', static function () {
    global $wpdb;
    $table = carritoloop_table();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Requeue undelivered privacy events in the plugin table.
    $wpdb->query($wpdb->prepare("UPDATE %i SET state='pending' WHERE state IN ('discarded','failed')
        AND (kind IN ('privacidad','pedidos') OR (kind='permiso' AND INSTR(payload,%s)>0))", $table, CARRITOLOOP_REVOKED_MARKER));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Expire completed or disposable events.
    $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE kind<>'conciliacion' AND expires <= %d
        AND (state IN ('sent','rejected') OR NOT (kind IN ('privacidad','pedidos') OR (kind='permiso' AND INSTR(payload,%s)>0)))",
        $table, time(), CARRITOLOOP_REVOKED_MARKER));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schedule only events currently due for processing.
    $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE state IN ('pending','reconcile') AND due<=%d ORDER BY due,id LIMIT 100", $table, time()));
    foreach ($ids as $id) {
        as_enqueue_async_action('carritoloop_deliver', array((int) $id), 'carrito-loop', true);
    }
});

// Protocol identifiers stay stable across locales; these labels are for display.
function carritoloop_event_label($kind) {
    switch ($kind) {
        case 'carritos':
            return __('Cart', 'carrito-loop');
        case 'pedidos':
            return __('Order', 'carrito-loop');
        case 'permiso':
            return __('Consent', 'carrito-loop');
        case 'stock':
            return __('Stock', 'carrito-loop');
        case 'privacidad':
            return __('Privacy', 'carrito-loop');
        default:
            return __('Event', 'carrito-loop');
    }
}

add_action('carritoloop_deliver', 'carritoloop_deliver');
function carritoloop_deliver($id) {
    global $wpdb;
    $table = carritoloop_table();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current delivery state and eligibility before claiming the event.
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM %i WHERE id=%d AND state IN ('pending','reconcile')
            AND (expires>%d OR kind IN ('privacidad','pedidos') OR (kind='permiso' AND INSTR(payload,%s)>0))
            AND due<=%d",
        $table, $id, time(), CARRITOLOOP_REVOKED_MARKER, time()
    ));
    if (!$row) {
        return;
    }
    // Lease recovers after a worker crash. The remote event is idempotent.
    $now = time();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the event with a conditional update to avoid concurrent delivery.
    if (!$wpdb->query($wpdb->prepare("UPDATE %i SET due=%d WHERE id=%d AND state IN ('pending','reconcile') AND due<=%d", $table, $now + 120, $id, $now))) {
        return;
    }
    $data = json_decode($row->payload, true);
    $critical = in_array($row->kind, array('privacidad', 'pedidos'), true) || ($row->kind === 'permiso' && $data['evento']['accion'] === 'revocado');
    // A later checkbox transition must never overtake a retried grant.
    if ($row->kind === 'permiso') {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check live predecessor state to preserve the order of consent events.
        $previous = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE cart=%s AND kind='permiso' AND id<%d
                AND (state='pending' OR (INSTR(payload,%s)>0 AND state NOT IN ('sent','rejected'))) LIMIT 1",
            $table, $row->cart, $id, CARRITOLOOP_REVOKED_MARKER
        ));
        if ($previous || $wpdb->last_error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Defer this event while a previous consent event is pending.
            $wpdb->update($table, array('due' => time() + 60), array('id' => $id));
            return;
        }
    }
    if ($row->kind === 'carritos' && !empty($data['telefono'])) {
        // A later checkbox supersedes older captures.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the most recent consent decision before sending a phone number.
        $parent = $wpdb->get_row($wpdb->prepare("SELECT id,state,payload FROM %i WHERE cart=%s
            AND destination=%s AND kind='permiso' ORDER BY id DESC LIMIT 1", $table, $row->cart, $row->destination));
        if ($wpdb->last_error) {
            return; // El lease vence y el barrido reintenta la consulta.
        }
        $grant = $parent ? json_decode($parent->payload, true)['evento'] : null;
        $matches = $grant && (int) $parent->id < $id && $grant['accion'] === 'otorgado' && $grant['telefono'] === $data['telefono']
            && (int) $row->grant_id === (int) $parent->id;
        if ($matches && $parent->state === 'pending') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Wait for confirmation of the grant before sending contact data.
            $wpdb->update($table, array('due' => time() + 60), array('id' => $id));
            return;
        }
        if (!$matches || $parent->state !== 'sent') {
            $data['telefono'] = null;
            $row->payload = carritoloop_json($data);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove the phone number from this stored event when its grant is invalid.
            $wpdb->update($table, array('payload' => $row->payload), array('id' => $id));
        }
    }
    $config = carritoloop_config();
    $mismatch = !$config || $row->destination !== carritoloop_destination($config);
    if ($mismatch && $row->kind === 'privacidad' && (int) $row->expires <= time()) {
        carritoloop_retire_erasure($row);
        return;
    }
    if ($mismatch) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Persist the retry or discard decision for this destination.
        $wpdb->update($table, array('state' => $critical ? ($row->kind === 'permiso' ? 'reconcile' : 'pending') : 'discarded', 'due' => time() + ($critical ? 21600 : 300)), array('id' => $id, 'kind' => $row->kind));
        return;
    }
    $status = carritoloop_send_event($row, $config, 8);
    $attempt = (int) $row->attempts + 1;
    $success = $status === 204;
    $reconcile = $row->kind === 'permiso' && $critical && in_array($status, array(401, 403, 404), true);
    $rejected = !$reconcile && $critical && $row->kind === 'permiso' && $status >= 400 && $status < 500
        && !in_array($status, array(408, 429), true);
    if ($rejected) {
        /* translators: %d: HTTP response status code. */
        update_option('carritoloop_revocation_error', sprintf(__('A consent withdrawal was rejected (HTTP %d). Check the connection and contact support to complete the opt-out.', 'carrito-loop'), $status), false);
    }
    $permanent_client_error = $status >= 400 && $status < 500 && !in_array($status, array(408, 429), true);
    $review = ($row->kind === 'privacidad' && $status === 409)
        || ($row->kind === 'pedidos' && $permanent_client_error && $attempt >= 8);
    $retry = !$review && !$rejected && !$success && ($critical || !$status || $status >= 500 || in_array($status, array(408, 429), true));
    if ($retry && $row->kind === 'privacidad' && (int) $row->expires <= time()) {
        carritoloop_retire_erasure($row);
        return;
    }
    $delay = min(21600, 60 * (2 ** min($attempt - 1, 9)));
    if ($reconcile) {
        $delay = 21600;
    }
    $state = $success ? 'sent' : ($reconcile ? 'reconcile' : ($retry ? 'pending' : ($rejected ? 'rejected' : 'failed')));
    if ($review) {
        $state = 'review';
    }
    if ($success && $row->kind === 'privacidad') {
        // El ACK abarca estos carritos y este teléfono. Un 409 ambiguo mantiene cada retiro en conciliación.
        foreach ($data['carritos'] ?? array() as $cart) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove matching withdrawals only after the corresponding erasure is acknowledged.
            if ($data['telefono'] !== null && $wpdb->query($wpdb->prepare("DELETE FROM %i
                WHERE kind='permiso' AND INSTR(payload,%s)>0 AND email='' AND expires=0 AND id<%d
                AND destination=%s AND cart=%s AND INSTR(payload,%s)>0", $table, CARRITOLOOP_REVOKED_MARKER, $id, $row->destination, $cart,
                '"telefono":' . carritoloop_json($data['telefono']))) === false) {
                return; // Repetir el ACK idempotente después del lease.
            }
        }
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record delivery state and the next retry directly in the work queue.
    $wpdb->update($table, array('attempts' => $attempt, 'state' => $state,
        'due' => time() + $delay), array('id' => $id, 'kind' => $row->kind));
    if ($success && $row->kind === 'privacidad') {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete the acknowledged erasure notice from the queue.
        $wpdb->delete($table, array('id' => $id, 'kind' => 'privacidad'));
    }
    $latest = $reconcile ? carritoloop_config() : $config;
    if ($reconcile && $latest !== $config) {
        // Si cambió la conexión durante el POST, el hook pudo correr antes de que existiera este estado.
        $delay = 0;
        $wake = array('due' => time());
        if (carritoloop_same_capture_endpoint($config, $latest)) {
            $wake['destination'] = carritoloop_destination($latest);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Wake the claimed event after a concurrent change of connection.
        $wpdb->update($table, $wake, array('id' => $id, 'state' => 'reconcile'));
    }
    if ($retry) {
        as_schedule_single_action(time() + $delay, 'carritoloop_deliver', array((int) $id), 'carrito-loop');
    }
    /* translators: 1: event type, 2: HTTP response status code, 3: UTC date and time. */
    update_option('carritoloop_delivery', sprintf(__('Last delivery of %1$s · HTTP %2$d · %3$s UTC', 'carrito-loop'),
        carritoloop_event_label($row->kind), $status, gmdate('Y-m-d H:i:s')), false);
}

add_filter('wp_privacy_personal_data_exporters', static function ($items) {
    $items['carrito-loop'] = array('exporter_friendly_name' => __('Carrito Loop', 'carrito-loop'), 'callback' => 'carritoloop_export');
    return $items;
});
add_filter('wp_privacy_personal_data_erasers', static function ($items) {
    // Leer los datos de facturación antes del borrador propio de WooCommerce.
    return array('carrito-loop' => array('eraser_friendly_name' => __('Carrito Loop', 'carrito-loop'), 'callback' => 'carritoloop_erase')) + $items;
}, PHP_INT_MAX);

// The WordPress privacy workflow identifies a person by email.
function carritoloop_privacy_rows($email, $offset) {
    global $wpdb;
    if (!is_email($email)) {
        return array();
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export one page of the active queue.
    return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE email=%s ORDER BY id LIMIT 50 OFFSET %d',
        carritoloop_table(), $email, $offset));
}

function carritoloop_export($email, $page = 1) {
    $rows = carritoloop_privacy_rows($email, max(0, $page - 1) * 50);
    $items = array();
    foreach ($rows as $row) {
        $data = json_decode($row->payload, true);
        unset($data['urlRecuperacion']); // Bearer link.
        $items[] = array('group_id' => 'carrito-loop', 'group_label' => __('Carrito Loop', 'carrito-loop'), 'item_id' => 'carritoloop-' . $row->id,
            'data' => array(array('name' => carritoloop_event_label($row->kind), 'value' => esc_html(carritoloop_json($data)))));
    }
    return array('data' => $items, 'done' => count($rows) < 50);
}

function carritoloop_erase($email, $page = 1) {
    global $wpdb;
    $table = carritoloop_table();
    $failure = array('items_removed' => false, 'items_retained' => true, 'done' => true,
        'messages' => array(__('Could not prepare the erasure. Check the Carrito Loop connection and try again.', 'carrito-loop')));
    if (!is_email($email)) {
        return $failure;
    }
    $config = carritoloop_config();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue the external erasure and remove local data in one transaction.
    if ($wpdb->query('START TRANSACTION') === false) {
        return $failure;
    }
    try {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the events while erasing and queuing privacy notices.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE email=%s ORDER BY id LIMIT 50 FOR UPDATE', $table, $email));
        if ($wpdb->last_error) {
            throw new RuntimeException();
        }
        $orders = wc_get_orders(array('billing_email' => $email, 'limit' => 50, 'page' => max(1, (int) $page),
            'orderby' => 'ID', 'order' => 'ASC', 'type' => 'shop_order'));
        $notices = array();
        $collect = static function ($destination, $phone, $cart, $order) use (&$notices, $email) {
            $phone = is_string($phone) && strlen($phone) <= 100 ? trim($phone) : '';
            $key = $destination . '|' . $phone;
            if (!isset($notices[$key])) {
                $notices[$key] = array('destination' => $destination, 'email' => $email,
                    'telefono' => $phone ?: null, 'carritos' => array(), 'pedidos' => array());
            }
            if ($cart) {
                $notices[$key]['carritos'][] = $cart;
            }
            if ($order) {
                $notices[$key]['pedidos'][] = (string) $order;
            }
        };
        $current = $config ? carritoloop_destination($config) : '';
        foreach ($orders as $order) {
            $mark = function_exists('carritoloop_order_mark') ? carritoloop_order_mark($order) : '';
            $phone = $order->get_billing_phone() ?: $order->get_shipping_phone();
            $cart_id = $order->get_meta('_carritoloop_cart_id');
            $order_id = $order->get_id();
            // An unmarked order older than the current link never reached it: do not hand its data to that link.
            // It stays recorded for manual reconciliation, like erasures of a previous link.
            if ($mark === '' && (!$config || carritoloop_order_predates_link($order, $config))) {
                if (!carritoloop_add_manual_erasure('sin_vinculo', $order_id, time())) {
                    throw new RuntimeException();
                }
                continue;
            }
            // Keep the recorded destination even when another store is connected.
            $collect($mark !== '' ? $mark : $current, $phone, $cart_id, $order_id);
        }
        foreach ($rows as $row) {
            $data = json_decode($row->payload, true);
            $collect($row->destination, $data['telefono'] ?? $data['evento']['telefono'] ?? '',
                $row->kind === 'pedidos' ? ($data['carritoExternoId'] ?? '') : $row->cart, $data['pedidoExternoId'] ?? '');
        }
        $messages = array();
        if ((int) $page === 1 && !$orders && !$rows) {
            if ($config) {
                // Checkout contacts can outlive their local queue rows. Email only: the account phone is not evidence that this link ever received it.
                $collect($current, '', '', '');
            } else {
                $case_reference = carritoloop_add_manual_erasure('sin_vinculo', null, time());
                if (!$case_reference) {
                    throw new RuntimeException();
                }
                /* translators: %s: stable local erasure case reference. */
                $messages[] = sprintf(__('Reconciliation pending. Keep case reference %s from WooCommerce → Carrito Loop.', 'carrito-loop'), $case_reference);
            }
        }
        foreach ($notices as $notice) {
            $destination = $notice['destination'];
            unset($notice['destination']);
            $carts = array_chunk(array_values(array_unique($notice['carritos'])), 50);
            $ids = array_chunk(array_values(array_unique($notice['pedidos'])), 50);
            for ($i = 0; $i < max(1, count($carts), count($ids)); $i++) {
                $notice['eventoId'] = wp_generate_uuid4();
                $notice['carritos'] = $carts[$i] ?? array();
                $notice['pedidos'] = $ids[$i] ?? array();
                if (!$notice['pedidos']) {
                    /* translators: %s: stable local erasure case reference. */
                    $messages[] = sprintf(__('Erasure reference for a request without an order: %s.', 'carrito-loop'), carritoloop_case_reference($notice['eventoId']));
                }
                // El barrido entrega sólo después del commit, incluso si cae WordPress.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the erasure notice within the same transaction as local deletion.
                if (!$wpdb->insert($table, array('kind' => 'privacidad', 'cart' => $notice['eventoId'], 'email' => '',
                    'destination' => $destination, 'payload' => carritoloop_json($notice), 'state' => 'pending',
                    'due' => time(), 'expires' => time() + WEEK_IN_SECONDS))) {
                    throw new RuntimeException();
                }
            }
        }
        foreach ($rows as $row) {
            if ($row->kind === 'permiso' && json_decode($row->payload, true)['evento']['accion'] === 'revocado'
                && !in_array($row->state, array('sent','rejected'), true)) {
                // Retener sólo el aviso mientras se confirma el retiro o el borrado de su identidad.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove identifying fields from withdrawals awaiting acknowledgement.
                if ($wpdb->update($table, array('email' => '', 'expires' => 0), array('id' => $row->id)) === false) {
                    throw new RuntimeException();
                }
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Delete each erased event from the plugin queue.
            if (!$wpdb->delete($table, array('id' => $row->id))) {
                throw new RuntimeException();
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit the erasure and the notices together.
        if ($wpdb->query('COMMIT') === false) {
            throw new RuntimeException();
        }
        return array('items_removed' => (bool) $rows, 'items_retained' => false, 'messages' => $messages,
            'done' => count($rows) < 50 && count($orders) < 50);
    } catch (Throwable $error) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back both the notices and deletions if erasure fails.
        $wpdb->query('ROLLBACK');
        return $failure;
    }
}
