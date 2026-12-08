<?php
if (!defined('ABSPATH')) {
    exit;
}

// Keep only Woo order numbers and UUIDs generated for Carrito Loop carts.
function carritoloop_manual_payload($payload, $created) {
    $orders = array_filter($payload['pedidos'] ?? array(), static function ($order) {
        return is_scalar($order) && ctype_digit((string) $order);
    });
    $carts = array_filter((array) ($payload['carritos'] ?? array()), static function ($cart) {
        return is_string($cart) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $cart);
    });
    return array('pedidos' => array_values($orders), 'carritos' => array_values($carts), 'created' => (int) $created);
}

// Older Woo order metadata can contain arbitrary strings. Retain only a protocol destination.
function carritoloop_manual_destination($value) {
    return $value === 'sin_vinculo' || preg_match('/^[0-9a-f]{64}$/D', $value) ? $value : 'desconocido';
}

function carritoloop_case_reference($event) {
    return substr(hash('sha256', $event), 0, 16);
}

function carritoloop_add_manual_erasure($destination, $order, $created) {
    global $wpdb;
    $event = wp_generate_uuid4();
    $saved = $wpdb->insert(carritoloop_table(), array('kind' => 'conciliacion', 'cart' => $event,
        'email' => '', 'destination' => carritoloop_manual_destination($destination),
        'payload' => carritoloop_json(carritoloop_manual_payload(array('pedidos' => array($order)), $created)),
        'state' => 'requiere_conciliacion', 'due' => 0, 'expires' => 0));
    return $saved ? carritoloop_case_reference($event) : false;
}

// The old option is retired atomically. A foreign queue row already represents all its order IDs.
function carritoloop_import_erasures() {
    global $wpdb;
    $option = 'carritoloop_foreign_erasures';
    if (get_option($option, null) === null) {
        return true;
    }
    if ($wpdb->query('START TRANSACTION') === false) {
        return false;
    }
    try {
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s FOR UPDATE', $wpdb->options, $option));
        if ($wpdb->last_error) {
            throw new RuntimeException();
        }
        $pending = $raw === null ? array() : maybe_unserialize($raw);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,destination,payload,expires FROM %i WHERE kind='privacidad' AND state NOT IN ('sent','rejected')", carritoloop_table()));
        if ($wpdb->last_error || !is_array($pending)) {
            throw new RuntimeException();
        }
        foreach ($rows as $row) {
            foreach (json_decode($row->payload, true)['pedidos'] ?? array() as $order) {
                $key = $row->destination . ':' . $order;
                if (!isset($pending[$key])) {
                    continue;
                }
                // Keep the first claim date even if this is a later eraser run for the same order.
                $expiry = (int) $pending[$key] + WEEK_IN_SECONDS;
                if ((!$row->expires || $row->expires > $expiry)
                    && $wpdb->update(carritoloop_table(), array('expires' => $expiry), array('id' => $row->id, 'kind' => 'privacidad')) === false) {
                    throw new RuntimeException();
                }
                $row->expires = $row->expires ? min($row->expires, $expiry) : $expiry;
                unset($pending[$key]);
            }
        }
        foreach ($pending as $key => $created) {
            $split = strrpos($key, ':');
            if ($split === false || !carritoloop_add_manual_erasure(substr($key, 0, $split), substr($key, $split + 1), $created)) {
                throw new RuntimeException();
            }
        }
        if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s', $wpdb->options, $option)) === false
            || $wpdb->query('COMMIT') === false) {
            throw new RuntimeException();
        }
        wp_cache_delete($option, 'options');
        wp_cache_delete('alloptions', 'options');
        return true;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        return false;
    }
}

function carritoloop_manual_candidates($config, $id = null) {
    global $wpdb;
    $destination = $config ? carritoloop_destination($config) : '';
    $filter = $id === null ? '' : $wpdb->prepare(' AND id=%d', $id);
    return $wpdb->get_results($wpdb->prepare("SELECT id,cart,kind,state,destination,payload,expires FROM %i
        WHERE (state='requiere_conciliacion' OR (kind='privacidad' AND (state='review' OR
        (state IN ('pending','reconcile','failed','discarded') AND destination<>%s))))", carritoloop_table(), $destination) . $filter . ' ORDER BY id');
}

function carritoloop_erasure_summary($row) {
    $data = json_decode($row->payload, true);
    return carritoloop_manual_payload($data, $data['created'] ?? max(0, (int) $row->expires - WEEK_IN_SECONDS));
}

function carritoloop_resolve_erasure($id, $config) {
    global $wpdb;
    $rows = carritoloop_manual_candidates($config, $id);
    if (!$rows || $rows[0]->state !== 'requiere_conciliacion') {
        return false;
    }
    $row = $rows[0];
    check_admin_referer('carritoloop_resolve_' . $id . '_' . $row->cart);
    $summary = carritoloop_erasure_summary($row);
    $summary['resolved_by'] = get_current_user_id();
    $summary['resolved_at'] = time();
    return 1 === $wpdb->query($wpdb->prepare("UPDATE %i SET kind='conciliacion',state='resuelto',payload=%s,destination=%s,email='',due=0,expires=0
        WHERE id=%d AND cart=%s AND kind=%s AND state='requiere_conciliacion'",
        carritoloop_table(), carritoloop_json($summary), carritoloop_manual_destination($row->destination), $id, $row->cart, $row->kind));
}

function carritoloop_retire_erasure($row) {
    global $wpdb;
    $wpdb->update(carritoloop_table(), array('state' => 'requiere_conciliacion', 'kind' => 'conciliacion',
        'destination' => carritoloop_manual_destination($row->destination),
        'payload' => carritoloop_json(carritoloop_erasure_summary($row)), 'due' => 0, 'expires' => 0),
        array('id' => $row->id, 'kind' => 'privacidad', 'state' => $row->state));
}
