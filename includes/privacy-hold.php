<?php
if (!defined('ABSPATH')) {
    exit;
}

const CARRITOLOOP_REVOKED_MARKER = '"accion":"revocado"';
const CARRITOLOOP_PENDING_PRIVACY_SQL = "state NOT IN ('sent','rejected','resuelto')
    AND (kind IN ('privacidad','conciliacion') OR (kind='permiso' AND INSTR(payload,%s)>0))";

// Lock both InnoDB tables across the transfer and the DDL. MySQL commits before DROP:
// if DROP fails, the transfer has already committed and the hold is empty on retry.
function carritoloop_restore_privacy_hold($queue) {
    global $wpdb;
    $hold = $wpdb->prefix . 'carritoloop_privacy_hold';
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($hold)));
    if ($wpdb->last_error || $exists === null) {
        return !$wpdb->last_error;
    }
    // dbDelta can leave an older table's storage engine untouched.
    foreach (array($queue, $hold) as $table) {
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)));
        if (!$status || strcasecmp((string) $status->Engine, 'InnoDB') !== 0) {
            return false;
        }
    }
    if ($wpdb->query('SET autocommit=0') === false) {
        return false;
    }
    try {
        if ($wpdb->query($wpdb->prepare('LOCK TABLES %i WRITE, %i WRITE', $hold, $queue)) === false) {
            return false;
        }
        // Fresh ids avoid collisions with active events. Keep relative order within each source.
        if ($wpdb->query($wpdb->prepare("INSERT INTO %i (cart,kind,destination,payload,email,state,due,expires)
            SELECT cart,kind,destination,payload,'',CASE WHEN kind='conciliacion' THEN 'requiere_conciliacion' ELSE 'pending' END,0,
                CASE WHEN kind='privacidad' THEN %d ELSE 0 END FROM %i WHERE @@session.autocommit=0 ORDER BY id", $queue, time() + WEEK_IN_SECONDS, $hold)) === false
            || $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE @@session.autocommit=0', $hold)) === false
            || $wpdb->query('COMMIT') === false) {
            return false;
        }
        // wpdb can reconnect and retry a query on a new autocommit connection.
        // A lost transaction leaves its source intact; never drop it on an apparent COMMIT.
        $remaining = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $hold));
        if ($remaining || $wpdb->last_error) {
            return false;
        }
        return $wpdb->query($wpdb->prepare('DROP TABLE %i', $hold)) !== false;
    } finally {
        $wpdb->query('ROLLBACK');
        $wpdb->query('UNLOCK TABLES');
        $wpdb->query('SET autocommit=1');
    }
}
