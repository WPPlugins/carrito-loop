<?php
if (!defined('ABSPATH') || !defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/privacy-hold.php';
require_once __DIR__ . '/includes/transport.php';
require_once __DIR__ . '/includes/protocol.php';
require_once __DIR__ . '/includes/pairing.php';

// Return null on a lookup error so an inaccessible table never looks empty.
function carritoloop_uninstall_table_exists($table) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check which plugin and option tables actually exist on this site.
    $name = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    return $wpdb->last_error ? null : $name === $table;
}

function carritoloop_uninstall_inspect_site($options) {
    global $wpdb;
    $active = $wpdb->prefix . 'carritoloop_events';
    $exists = carritoloop_uninstall_table_exists($active);
    if ($exists === null) {
        return null;
    }
    $queues = $exists ? array($active) : array();
    // Queues retired by an interrupted uninstall: unique names, resumed as they are.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Find retired plugin queues left by an interrupted uninstall.
    $retired = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($active . '_rt') . '%'));
    if ($wpdb->last_error) {
        return null;
    }
    foreach ($retired as $table) {
        if (preg_match('/^' . preg_quote($active, '/') . '_rt[0-9a-f]{8}$/D', $table)) {
            $queues[] = $table;
        }
    }
    if (!$queues) {
        // New multisite records can exist before WordPress initializes their tables.
        $has_options = carritoloop_uninstall_table_exists($wpdb->options);
        if ($has_options === null) {
            return null;
        }
        if (!$has_options) {
            return array();
        }
        // A failed installation may have saved options without creating its queue.
        $installed = false;
        foreach ($options as $option) {
            $value = get_option($option, null);
            if ($wpdb->last_error) {
                return null;
            }
            if ($value !== null) {
                $installed = true;
                break;
            }
        }
        if (!$installed) {
            return array();
        }
    }
    return array('queues' => $queues);
}

// Walk the authoritative WooCommerce store, including draft and trashed orders.
// Reading by page is stable across meta deletion because the query only filters by status.
function carritoloop_uninstall_order_meta() {
    global $wpdb;
    $keys = array('_carritoloop_cart_id', '_carritoloop_destination');
    $statuses = array_unique(array_merge(array_keys(wc_get_order_statuses()), array('trash', 'draft', 'auto-draft', 'wc-checkout-draft')));
    $page = 1;
    do {
        $orders = wc_get_orders(array('type' => 'shop_order', 'status' => $statuses,
            'limit' => 100, 'page' => $page++, 'orderby' => 'ID', 'order' => 'ASC'));
        if (!is_array($orders) || $wpdb->last_error) {
            return false;
        }
        foreach ($orders as $order) {
            $changed = false;
            foreach ($keys as $key) {
                if ($order->meta_exists($key)) {
                    $order->delete_meta_data($key);
                    $changed = true;
                }
            }
            if ($changed) {
                // Let WooCommerce sync the authoritative store and its backup when enabled.
                if (!$order->save() || $wpdb->last_error) {
                    return false;
                }
            }
        }
    } while (count($orders) === 100);
    return true;
}

// Attempt delivery outside DB locks. Only a 204 authorizes deleting that exact payload.
function carritoloop_uninstall_send($queue, $configs, $budget) {
    global $wpdb;
    if (!$configs || !$budget->remaining) {
        return true;
    }
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id,cart,kind,destination,payload FROM %i WHERE "
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CARRITOLOOP_PENDING_PRIVACY_SQL is a fixed plugin constant (no user input) whose only value goes through its own %s placeholder.
        . CARRITOLOOP_PENDING_PRIVACY_SQL . " AND kind<>'conciliacion' ORDER BY id LIMIT %d", $queue, CARRITOLOOP_REVOKED_MARKER, $budget->remaining));
    if ($wpdb->last_error) {
        return false;
    }
    foreach ($rows as $row) {
        if (!isset($configs[$row->destination])) {
            continue;
        }
        $budget->deadline = $budget->deadline ?? microtime(true) + 8;
        $timeout = min(2, (int) floor($budget->deadline - microtime(true)));
        if ($timeout < 1) {
            $budget->remaining = 0;
            break;
        }
        --$budget->remaining;
        try {
            $status = carritoloop_send_event($row, $configs[$row->destination], $timeout);
        } catch (Throwable $error) {
            continue;
        }
        if ($status === 204 && $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id=%d AND destination=%s
            AND kind=%s AND BINARY payload=BINARY %s', $queue, $row->id, $row->destination, $row->kind, $row->payload)) === false) {
            return false;
        }
    }
    return true;
}

function carritoloop_uninstall_queue($queue, $configs, $budget) {
    global $wpdb;
    $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $queue));
    if ($wpdb->last_error || array_diff(array('kind','payload','state'), $columns)) {
        // An unreadable/unknown schema cannot safely be declared free of notices.
        return false;
    }
    $hold = $wpdb->prefix . 'carritoloop_privacy_hold';
    $where = CARRITOLOOP_PENDING_PRIVACY_SQL;
    $readable = !array_diff(array('id','cart','destination'), $columns);
    if ($readable && !carritoloop_uninstall_send($queue, $configs, $budget)) {
        return false;
    }
    // A worker started before uninstall could still enqueue between the last SELECT and DROP.
    // Retire the queue under a unique name first (atomic, and needs no LOCK TABLES, which
    // some shared hosts deny): late writers then fail instead of having a notice dropped.
    if (!preg_match('/_rt[0-9a-f]{8}$/D', $queue)) {
        // Short random suffix: stays under MySQL's 64-character limit and never collides in practice.
        $retired = $queue . '_rt' . bin2hex(random_bytes(4));
        if ($wpdb->query($wpdb->prepare('ALTER TABLE %i RENAME TO %i', $queue, $retired)) === false) {
            return false;
        }
        $queue = $retired;
    }
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CARRITOLOOP_PENDING_PRIVACY_SQL is a fixed plugin constant (no user input) whose only value goes through its own %s placeholder.
    $pending = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE " . $where . ' LIMIT 1', $queue, CARRITOLOOP_REVOKED_MARKER));
    if ($wpdb->last_error) {
        return false;
    }
    if (!$pending) {
        return $wpdb->query($wpdb->prepare('DROP TABLE %i', $queue)) !== false;
    }
    if (!$readable || $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i', $hold) . " (
        id bigint unsigned NOT NULL AUTO_INCREMENT, fingerprint binary(32) NOT NULL,
        cart varchar(64) NOT NULL, kind varchar(16) NOT NULL, destination char(64) NOT NULL,
        payload longtext NOT NULL, PRIMARY KEY (id), UNIQUE KEY (fingerprint)
    ) ENGINE=InnoDB " . $wpdb->get_charset_collate()) === false) {
        return false;
    }
    // The same event can exist in active and retired queues, or reappear after an interrupted run.
    $copy = "INSERT INTO %i (fingerprint,cart,kind,destination,payload)
        SELECT UNHEX(SHA2(CONCAT_WS('|',destination,cart,kind,payload),256)),cart,kind,destination,payload FROM %i
        WHERE " . $where . ' ORDER BY id ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint)';
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- CARRITOLOOP_PENDING_PRIVACY_SQL is a fixed plugin constant (no user input) whose only value goes through its own %s placeholder.
    if ($wpdb->query($wpdb->prepare($copy, $hold, $queue, CARRITOLOOP_REVOKED_MARKER)) === false) {
        return false;
    }
    return $wpdb->query($wpdb->prepare('DROP TABLE %i', $queue)) !== false;
}

function carritoloop_uninstall_remove_site($tables, $options, $budget) {
    global $wpdb;
    $config = get_option('carritoloop_config', array());
    $configs = array();
    if (!empty($config['url']) && !empty($config['clavePublica']) && !empty($config['secreto']) && carritoloop_site_config($config)) {
        $configs[carritoloop_destination($config)] = $config;
    }
    if (!carritoloop_uninstall_order_meta()) {
        return false;
    }
    foreach ($tables['queues'] as $queue) {
        if (!carritoloop_uninstall_queue($queue, $configs, $budget)) {
            return false;
        }
    }
    // A late worker may have recreated a queue meanwhile: sweep once more before removing options.
    $again = carritoloop_uninstall_inspect_site($options);
    if ($again === null) {
        return false;
    }
    foreach ($again['queues'] ?? array() as $queue) {
        if (!carritoloop_uninstall_queue($queue, array(), $budget)) {
            return false;
        }
    }
    if (!empty($config['paired_origin'])) {
        carritoloop_pair_control('revocar', $config);
    }
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('', array(), 'carrito-loop');
    }
    foreach ($options as $option) {
        if (!delete_option($option) && (get_option($option, null) !== null || $wpdb->last_error)) {
            return false;
        }
    }
    return true;
}

function carritoloop_uninstall_on_site($site_id, $callback, ...$args) {
    $switched = (int) $site_id !== get_current_blog_id();
    if ($switched) {
        switch_to_blog($site_id);
    }
    try {
        return $callback(...$args);
    } finally {
        if ($switched) {
            restore_current_blog();
        }
    }
}

function carritoloop_uninstall() {
    global $wpdb;
    $options = array('carritoloop_config', 'carritoloop_pair_pending', 'carritoloop_test', 'carritoloop_delivery',
        'carritoloop_revocation_error', 'carritoloop_queue_version', 'carritoloop_renewal', 'carritoloop_checkout_key',
        'carritoloop_connection_migrated');
    $sites = array(get_current_blog_id());
    if (is_multisite()) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall checks every current site across all networks before deleting anything.
        $sites = $wpdb->get_col($wpdb->prepare('SELECT blog_id FROM %i ORDER BY blog_id', $wpdb->blogs));
        if (!$sites || $wpdb->last_error) {
            wp_die(esc_html__('Could not list network sites. Check the database and try uninstalling again.', 'carrito-loop'));
        }
    }
    $installed = array();
    foreach ($sites as $site_id) {
        $tables = carritoloop_uninstall_on_site($site_id, 'carritoloop_uninstall_inspect_site', $options);
        if ($tables === null) {
            wp_die(esc_html__('Could not read the local Carrito Loop tables. Check the WordPress database and try again.', 'carrito-loop'));
        }
        if ($tables) {
            $installed[$site_id] = $tables;
        }
    }
    if ($installed && !function_exists('wc_get_orders')) {
        wp_die(esc_html__('Activate WooCommerce to remove Carrito Loop order metadata, then try uninstalling again.', 'carrito-loop'));
    }
    $budget = (object) array('remaining' => 4, 'deadline' => null);
    foreach ($installed as $site_id => $tables) {
        if (!carritoloop_uninstall_on_site($site_id, 'carritoloop_uninstall_remove_site', $tables, $options, $budget)) {
            wp_die(esc_html__('Could not remove Carrito Loop data. Check the database and try uninstalling again.', 'carrito-loop'));
        }
    }
}

carritoloop_uninstall();
