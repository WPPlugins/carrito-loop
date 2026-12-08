<?php
if (!defined('ABSPATH')) {
    exit;
}

function carritoloop_order_mark($order) {
    if (!is_object($order) || !method_exists($order, 'get_meta')) {
        return '';
    }
    $mark = $order->get_meta('_carritoloop_destination');
    return is_string($mark) ? $mark : '';
}

function carritoloop_link_started_at($config) {
    if (!is_array($config) || !isset($config['linked_at']) || !is_numeric($config['linked_at'])) {
        return 0;
    }
    return (int) $config['linked_at'];
}

// True when the order was created before (or in the same second as) the link that is connected now.
function carritoloop_order_predates_link($order, $config) {
    $linked = carritoloop_link_started_at($config);
    if ($linked <= 0 || !is_object($order) || !method_exists($order, 'get_date_created')) {
        return false;
    }
    $created = $order->get_date_created();
    if (!is_object($created) || !method_exists($created, 'getTimestamp')) {
        return false;
    }
    // Same second as the link counts as historical: only strictly later orders are attributed to it.
    return $created->getTimestamp() <= $linked;
}

function carritoloop_same_destination($left, $right) {
    return is_string($left) && is_string($right) && $left !== '' && strlen($left) === strlen($right) && hash_equals($left, $right);
}

// True when this order belongs to the link that is connected now.
// An order created before that link is historical unless an integration attributes it explicitly.
function carritoloop_order_matches_link($order, $config) {
    $mark = carritoloop_order_mark($order);
    $current = carritoloop_destination($config);
    if ($mark !== '') {
        return carritoloop_same_destination($mark, $current);
    }
    if (carritoloop_order_predates_link($order, $config)) {
        return function_exists('apply_filters')
            && (bool) apply_filters('carritoloop_attribute_historical_order', false, $order, $current);
    }
    return true;
}

// Writes the current link once. An existing mark is never replaced. A draft from before this link stays unmarked.
function carritoloop_stamp_order_link($order) {
    $config = carritoloop_config();
    if (!$config || !is_object($order) || !method_exists($order, 'update_meta_data')) {
        return false;
    }
    $current = carritoloop_destination($config);
    $mark = carritoloop_order_mark($order);
    if ($mark !== '') {
        return carritoloop_same_destination($mark, $current);
    }
    if (!carritoloop_order_matches_link($order, $config)) {
        return false;
    }
    $order->update_meta_data('_carritoloop_destination', $current);
    return true;
}

function carritoloop_link_order($order) {
    $config = carritoloop_config();
    if (!$config || !is_object($order) || !method_exists($order, 'update_meta_data')) {
        return;
    }
    $link = carritoloop_destination($config);
    $existing = carritoloop_order_mark($order);
    if ($existing !== '' && !carritoloop_same_destination($existing, $link)) {
        return;
    }
    // A draft created before this link is not marked when checkout resumes.
    if ($existing === '' && !carritoloop_order_matches_link($order, $config)) {
        return;
    }
    $session = function_exists('WC') && WC() ? WC()->session : null;
    if ($session && method_exists($session, 'get')) {
        $cart = $session->get('carritoloop_cart');
        if (is_array($cart) && isset($cart['id'], $cart['destination']) && is_string($cart['destination'])
            && carritoloop_same_destination($cart['destination'], $link)) {
            $order->update_meta_data('_carritoloop_cart_id', $cart['id']);
        }
    }
    if ($existing === '') {
        $order->update_meta_data('_carritoloop_destination', $link);
    }
}

function carritoloop_stamp_created_order($order_id, $order = null) {
    if (!is_object($order) || !method_exists($order, 'update_meta_data')) {
        if (is_object($order_id) && method_exists($order_id, 'update_meta_data')) {
            $order = $order_id;
        } else {
            $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        }
    }
    if (!is_object($order) || !method_exists($order, 'update_meta_data')) {
        return;
    }
    $before = carritoloop_order_mark($order);
    // Admin and REST have no checkout session. Stamp the link only; do not borrow a cart from another screen.
    if (!carritoloop_stamp_order_link($order)) {
        return;
    }
    $after = carritoloop_order_mark($order);
    if ($before === '' && $after !== '' && method_exists($order, 'save_meta_data')) {
        $order->save_meta_data();
    }
}

function carritoloop_stamp_rest_order($order, $request = null, $creating = false) {
    if (!$creating) {
        return;
    }
    carritoloop_stamp_created_order(0, $order);
}

// Priority 1 runs before payment gateways on the same hook. The send path stamps again if a gateway still pays first.
add_action('woocommerce_checkout_create_order', 'carritoloop_link_order', 1);
add_action('woocommerce_checkout_order_created', 'carritoloop_stamp_created_order', 1);
add_action('woocommerce_store_api_checkout_update_order_meta', 'carritoloop_link_order', 1);
add_action('woocommerce_store_api_checkout_order_processed', 'carritoloop_stamp_created_order', 1);
add_action('woocommerce_new_order', 'carritoloop_stamp_created_order', 1, 2);
add_action('woocommerce_rest_insert_shop_order_object', 'carritoloop_stamp_rest_order', 1, 3);

// Read only the order that triggered the hook. Keep the stop notice usable for custom currencies.
function carritoloop_order_detail($order) {
    $created = $order->get_date_created();
    $currency = $order->get_currency();
    $total = (float) $order->get_total();
    if (!$created || !preg_match('/^[A-Z]{3}$/D', $currency) || !is_finite($total) || $total < 0 || $total >= 1e16) {
        return null;
    }
    $utc = static function ($date) {
        return $date ? gmdate('Y-m-d\TH:i:s\Z', $date->getTimestamp()) : null;
    };
    $phone = $order->get_billing_phone() ?: $order->get_shipping_phone();
    $email = $order->get_billing_email();
    $method = $order->get_payment_method();
    return array(
        'creadoEn' => $utc($created), 'pagadoEn' => $utc($order->get_date_paid()),
        'entregadoEn' => $utc($order->get_date_completed()), 'medioPago' => $method && strlen($method) <= 100 ? $method : null,
        'telefono' => $phone && strlen($phone) <= 100 ? $phone : null, 'email' => strlen($email) <= 254 && is_email($email) ? $email : null,
        'total' => $total, 'moneda' => $currency, 'reembolsado' => (float) $order->get_total_refunded() > 0,
    );
}

function carritoloop_order_notice($id, $state) {
    $order = wc_get_order($id);
    $config = carritoloop_config();
    if (!$order || !$config) {
        return;
    }
    // A gateway can mark the order paid before the create hooks run. Stamp it here when it belongs to this link.
    if (!carritoloop_order_matches_link($order, $config)) {
        return;
    }
    $before = carritoloop_order_mark($order);
    if ($before === '') {
        carritoloop_stamp_order_link($order);
        if (method_exists($order, 'save_meta_data') && carritoloop_order_mark($order) !== '') {
            $order->save_meta_data();
        }
    }
    $cart = $order->get_meta('_carritoloop_cart_id');
    $event = array('eventoId' => wp_generate_uuid4(), 'pedidoExternoId' => (string) $id,
        'carritoExternoId' => $cart ?: null, 'estado' => $state, 'ocurridoEn' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'));
    if (!empty($config['paired_origin'])) {
        $detail = carritoloop_order_detail($order);
        if ($detail !== null) {
            $event['detalle'] = $detail;
        }
    }
    carritoloop_enqueue('pedidos', $cart ?: 'order-' . $id, $order->get_billing_email(), $event, $config);
}
// Woo normalmente cambia el estado durante payment_complete. Extensiones de pago
// también pueden confirmar sin cambiar el estado. En ambos casos encolar una sola vez.
function &carritoloop_payments_in_progress() {
    static $payments = array();
    return $payments;
}
add_action('woocommerce_pre_payment_complete', static function ($id) {
    $payments = &carritoloop_payments_in_progress();
    $payments[$id] = false;
});
add_action('woocommerce_payment_complete', static function ($id) {
    $payments = &carritoloop_payments_in_progress();
    if (empty($payments[$id])) {
        carritoloop_order_notice($id, 'pagado');
    }
    unset($payments[$id]);
});
add_action('woocommerce_order_status_changed', static function ($id, $old, $new, $order) {
    $terminal = array('cancelled' => 'cancelado', 'refunded' => 'refunded', 'failed' => 'failed');
    if (isset($terminal[$new])) {
        carritoloop_order_notice($id, $terminal[$new]);
    } elseif ($order->is_paid() && !in_array($old, wc_get_is_paid_statuses(), true)) {
        carritoloop_order_notice($id, 'pagado');
    } else {
        return;
    }
    $payments = &carritoloop_payments_in_progress();
    if (isset($payments[$id])) {
        $payments[$id] = true;
    }
}, 10, 4);

add_action('woocommerce_cart_emptied', static function () {
    if (WC()->session) {
        WC()->session->__unset('carritoloop_cart');
        WC()->session->__unset('carritoloop_bound');
    }
});

// Woo dispara estos hooks al persistir un cambio de stock_status.
function carritoloop_stock_notice($id, $status, $product) {
    $config = carritoloop_config();
    if (!$config) {
        return;
    }
    $variation = $product->is_type('variation');
    $parent = $variation ? $product->get_parent_id() : $id;
    $event = array('eventoId' => wp_generate_uuid4(), 'productoId' => (string) $parent,
        'disponible' => $status === 'instock');
    if ($variation) {
        $event['varianteId'] = (string) $id;
    }
    if ($product->managing_stock() && $product->get_stock_quantity() !== null) {
        $event['cantidad'] = (int) $product->get_stock_quantity();
    }
    carritoloop_enqueue('stock', 'stock-' . $parent, '', $event, $config);
}
add_action('woocommerce_product_set_stock_status', 'carritoloop_stock_notice', 10, 3);
add_action('woocommerce_variation_set_stock_status', 'carritoloop_stock_notice', 10, 3);
