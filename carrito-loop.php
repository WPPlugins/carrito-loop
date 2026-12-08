<?php
/**
 * Plugin Name: Carrito Loop
 * Description: Connect your store to Carrito Loop to recover abandoned carts through WhatsApp with shopper consent.
 * Version: 0.6.3
 * Requires at least: 6.4
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: carrito-loop
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
define('CARRITOLOOP_VERSION', '0.6.3');
define('CARRITOLOOP_FILE', __FILE__);
foreach (array('protocol', 'storage', 'pairing', 'admin', 'checkout', 'orders') as $carritoloop_module) {
    require_once __DIR__ . '/includes/' . $carritoloop_module . '.php';
}
register_activation_hook(__FILE__, 'carritoloop_install');
register_deactivation_hook(__FILE__, static function () {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('', array(), 'carrito-loop');
    }
});
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        foreach (array('custom_order_tables', 'cart_checkout_blocks') as $feature) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility($feature, CARRITOLOOP_FILE, true);
        }
    }
});
