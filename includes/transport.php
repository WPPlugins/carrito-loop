<?php
if (!defined('ABSPATH')) {
    exit;
}

function carritoloop_config() {
    return carritoloop_site_config(get_option('carritoloop_config', array()));
}

// Host without scheme or a leading www. A subdirectory stays, so two installs on one domain do not match.
function carritoloop_origin_key($url) {
    if (!is_string($url) || $url === '') {
        return '';
    }
    $parts = wp_parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        return '';
    }
    if (isset($parts['scheme'])) {
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
    }
    $host = strtolower((string) $parts['host']);
    if (strncmp($host, 'www.', 4) === 0) {
        $host = substr($host, 4);
    }
    if ($host === '') {
        return '';
    }
    $key = $host;
    if (isset($parts['port'])) {
        $port = (int) $parts['port'];
        if ($port <= 0 || $port > 65535) {
            return '';
        }
        $key .= ':' . $port;
    }
    $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
    return $key . $path;
}

function carritoloop_same_install($left, $right) {
    $from = carritoloop_origin_key($left);
    $to = carritoloop_origin_key($right);
    return $from !== '' && $from === $to;
}

// The stored home option, never the URL of the current request. wp-admin on HTTPS and CLI on HTTP stay the same site.
function carritoloop_install_origin() {
    $home = get_option('home', '');
    if (!is_string($home) || carritoloop_origin_key($home) === '') {
        return '';
    }
    return $home;
}

function carritoloop_site_config($config) {
    if (!is_array($config)) {
        return array();
    }
    // A copied or moved database must never send the new site's customer data.
    if (!empty($config['paired_origin'])) {
        $services = carritoloop_pair_services();
        if (!$services || $config['paired_api'] !== $services['api'] || $config['url'] !== $services['receiver']
            || $config['paired_origin'] !== carritoloop_pair_origin()) {
            return array();
        }
        return $config;
    }
    // Manual connections are bound to this site's home. Scheme and a leading www do not make it a different store.
    $bound = $config['manual_origin'] ?? '';
    if (!is_string($bound) || !carritoloop_same_install($bound, carritoloop_install_origin())) {
        return array();
    }
    return $config;
}

// One pass on update: an older manual connection had no origin, so record the current home instead of stopping deliveries.
function carritoloop_migrate_connection() {
    if (get_option('carritoloop_connection_migrated', '')) {
        return;
    }
    $stored = get_option('carritoloop_config', array());
    if (!is_array($stored) || empty($stored['url']) || empty($stored['clavePublica'])) {
        update_option('carritoloop_connection_migrated', 1, false);
        return;
    }
    $changed = false;
    if (empty($stored['paired_origin']) && (!isset($stored['manual_origin']) || !is_string($stored['manual_origin']) || $stored['manual_origin'] === '')) {
        $home = carritoloop_install_origin();
        if ($home === '') {
            return;
        }
        $stored['manual_origin'] = $home;
        $changed = true;
    }
    if (empty($stored['linked_at'])) {
        $stored['linked_at'] = time();
        $changed = true;
    }
    if ($changed && update_option('carritoloop_config', $stored, false) === false) {
        return;
    }
    update_option('carritoloop_connection_migrated', 1, false);
}
add_action('plugins_loaded', 'carritoloop_migrate_connection', 1);

function carritoloop_destination($config) {
    return hash('sha256', $config['url'] . '|' . $config['clavePublica']);
}

function carritoloop_origin() {
    $url = wp_parse_url(home_url());
    return $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
}

function carritoloop_send_event($row, $config, $timeout) {
    $now = time();
    $headers = array('Content-Type' => 'application/json');
    if (!empty($config['paired_origin'])) {
        $headers['Origin'] = carritoloop_pair_origin();
    }
    $body = $row->payload;
    if ($row->kind === 'permiso') {
        $stored = json_decode($body, true);
        $event = $stored['evento'];
        if (!$stored['verificado']) {
            $event['telefonoVerificado'] = false;
        }
        $event = carritoloop_signed_permission($event, $config['secreto']);
        $body = carritoloop_json($event);
        $path = '/permiso/' . $config['clavePublica'];
    } else {
        $path = '/woo/v1/' . $config['clavePublica'] . '/' . $row->kind;
        $headers['X-CL-Timestamp'] = (string) $now;
        $headers['X-CL-Signature'] = carritoloop_signature($path, $now, $body, $config['secreto']);
    }
    $result = wp_safe_remote_post($config['url'] . $path, array('headers' => $headers, 'body' => $body,
        'timeout' => $timeout, 'redirection' => 0, 'limit_response_size' => 1024));
    return (int) wp_remote_retrieve_response_code($result);
}
