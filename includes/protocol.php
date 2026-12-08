<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function carritoloop_json($value) {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
}

function carritoloop_permission($phone, $action, $config, $cart, $stamp, $verified) {
    $event = array('telefono' => $phone, 'accion' => $action, 'texto' => $config['texto'],
        'version' => $config['version'], 'origen' => 'checkout', 'finalidad' => 'carritos',
        'carritoExternoId' => $cart, 'marca' => $stamp);
    return array('evento' => $event, 'verificado' => $verified);
}

function carritoloop_token($id, $expires, $key) {
    $data = $id . '.' . $expires;
    return $data . '.' . hash_hmac('sha256', 'restore.' . $data, $key);
}

function carritoloop_token_id($token, $key, $now) {
    if (!preg_match('/^([a-f0-9-]{36})\.([0-9]{10})\.([a-f0-9]{64})$/D', $token, $m)
        || (int) $m[2] <= $now || !hash_equals(carritoloop_token($m[1], $m[2], $key), $token)) {
        return false;
    }
    return $m[1];
}

function carritoloop_signature($path, $stamp, $body, $key) {
    return hash_hmac('sha256', "POST\n" . $path . "\n" . $stamp . "\n" . $body, $key);
}

function carritoloop_signed_permission($event, $secret) {
    ksort($event, SORT_STRING);
    $event['firma'] = hash_hmac('sha256', carritoloop_json($event), $secret);
    return $event;
}
