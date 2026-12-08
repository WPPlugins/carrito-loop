=== Carrito Loop ===
Contributors: carritoloop
Tags: woocommerce, whatsapp, abandoned cart, checkout
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.6.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Recover abandoned carts through your store's WhatsApp number. Shoppers opt in at checkout and can return to their saved cart from a message.

== Description ==

When a shopper reaches checkout and leaves without paying, Carrito Loop can send a WhatsApp reminder from your store's number. The message includes a link that restores the saved cart. Carrito Loop can answer questions about shipping, payments and exchanges using AI, and hand the conversation over to a person when needed. Reminders stop once the order is paid. Your Carrito Loop dashboard shows sales made after each message.

The checkout checkbox starts unchecked. Only shoppers who opt in receive WhatsApp reminders. Each message includes an unsubscribe button. Carrito Loop uses Meta's official WhatsApp Business API with your store's number.

You need WooCommerce 8.0 or later, a WhatsApp Business number and a paid [Carrito Loop account](https://carritoloop.com). Both classic and block checkout are supported. The plugin is free and open source. The service has a monthly subscription, and Meta bills messaging charges separately at its own rates.

= En español =

Recuperá carritos por WhatsApp desde el número de tu tienda. El comprador elige si quiere recibir mensajes y puede darse de baja. Desde el panel podés ver las ventas recuperadas. Para conectar tu tienda necesitás una cuenta paga de Carrito Loop.

== Installation ==

1. Activate WooCommerce, then install and activate Carrito Loop.
2. Open WooCommerce → Carrito Loop. Where one-click pairing is enabled, sign in as a WordPress administrator (manage_options), read the data-sharing notice and select Connect to Carrito Loop. Sign in or create your account and confirm your store address and account. Return to WordPress in the same tab. Pairing changes where customer data is sent, so a shop manager cannot approve it.
3. You can also start in Connections → WooCommerce in your dashboard. Enter the HTTPS address, open WordPress, check the displayed domain and account, and select Approve. Install and activate the plugin first if needed, then resume from the dashboard. For manual setup, sign in as a WordPress administrator, copy your connection code from the dashboard and save it in the plugin settings (under Advanced when pairing is enabled).
4. Test the connection to check that the service recognizes the public key and the store address.
5. Make sure your checkout asks for a phone number. The WhatsApp consent checkbox appears next to the phone field and starts unchecked. The consent text and version must match those approved by your store.

== Frequently Asked Questions ==

= Where can I check deliveries? =

WooCommerce → Carrito Loop shows the most recent HTTP result. For individual scheduled jobs, open WooCommerce → Status → Scheduled Actions and filter by the carrito-loop group. Job arguments contain internal identifiers.

= What happens if the service is unavailable? =

Shoppers can still check out. WordPress retries transport errors, rate limits and server errors while the event is valid. If the service rejects the key or consent text, check your connection settings. An order notice that receives a permanent HTTP rejection after eight attempts stays in the local queue for manual review. The settings page shows how many orders need attention.

= How does the plugin handle export and erasure requests? =

Use the personal data tools in WordPress to export or erase local records associated with an email address. Action Scheduler normally cleans up local events after seven days. Unconfirmed order and privacy notices are retained for delivery. Keep WooCommerce active when uninstalling so Carrito Loop can remove its order metadata through WooCommerce. Uninstalling attempts to deliver pending erasure and consent withdrawal notices before revoking the connection. Unconfirmed notices stay in a separate site-specific database table until reinstallation. Restore the original destination to resume delivery. A consent withdrawal rejected because of the credentials or endpoint stays in the queue for reconciliation. You can see pending withdrawals in settings. The plugin retries them every six hours and after you restore the original connection. You can correct the public key while keeping the original HTTPS origin and store secret. Erasure can proceed while reconciliation is pending.

= What if an erasure belongs to an earlier or unknown store connection? =

Open WooCommerce → Carrito Loop and review the erasure date, order numbers (or abbreviated cart IDs when available) and abbreviated destination. Contact soporte@carritoloop.com promptly with the store domain and these references. An alert highlights requests once they are two days old. If the original destination is still unavailable after a week, the plugin stops retrying that erasure and keeps a manual case. A WordPress administrator can mark the case resolved after support confirms the outcome for all affected orders and carts. WordPress records the administrator's internal ID and the time.

= How do I enable optional pairing in a test installation? =

One-click pairing requires HTTPS at the root of the site and CARRITOLOOP_UN_CLIC=1 on WordPress and CL_WOO_UN_CLIC=1 on the service. For an isolated staging coordinator, define CARRITOLOOP_ORIGEN_API and CARRITOLOOP_ORIGEN_WEB together in wp-config.php before loading WordPress. Use exact HTTPS origins with no port, path, credentials, query or fragment. The receiver defaults to that API origin; set CARRITOLOOP_ORIGEN_RECEPTOR explicitly if the staging receiver has a different HTTPS origin. The plugin rejects partial overrides. Browser approval, exchange and renewal then use the configured staging hosts.

== Screenshots ==

1. The connection settings under WooCommerce → Carrito Loop.
2. The optional WhatsApp checkbox at checkout.
3. Recovered sales in the Carrito Loop dashboard.

== External services ==

Carrito Loop is a paid service operated by MUSSO CANTERO S.R.L. and requires an account. Opening the settings or installing the plugin does not contact Carrito Loop. The integration starts when a merchant approves pairing or saves a manual connection code. Manual connections use the HTTPS service identified in that code.

* For optional one-click pairing, the browser shares the store address and short-lived pairing data with carritoloop.com. The service checks a temporary proof on the store's HTTPS origin. After confirmation, WordPress exchanges the authorization code and its private verifier directly with api.carritoloop.com for the signing credentials and consent wording. This flow does not request WooCommerce REST API keys.
* While paired, WordPress contacts the same service daily to renew the connection, and the service verifies the installation on its original domain. Disconnecting or uninstalling removes the local connection and attempts to revoke the paired key, even when the service is unavailable. If a site disappears, its last lease expires within 72 hours. After a failed renewal, WordPress displays an administrator notice and retries hourly. The original installation can renew for seven days after expiry if it still controls the domain and another owner has not claimed it. The merchant can also disconnect immediately in the dashboard. Reconnect and rotate key replaces the signing secret.

* When the merchant tests the connection, the plugin sends the store origin and public key to the service.
* During checkout, cart updates include a cart ID, timestamps, product and variation details, image URLs, quantities, prices, total, currency, a temporary recovery link and the shopper's email if entered. A cart can be sent without WhatsApp consent. Its phone number is included only after the service confirms the corresponding opt-in.
* When the shopper opts in or withdraws consent, the plugin sends the phone number, action, consent wording and version, timestamps, verification information and cart ID. A withdrawal identifies the number whose consent was withdrawn.
* Payment, cancellation, refund and failure events send the order ID, associated cart ID when available, status and timestamp. Paired installations also send order creation, payment and completion times, payment method, order total and currency, refund status, and the order email and phone if available. These contact details help match the order and stop reminders. An order does not grant WhatsApp consent. Stock changes send the product or variation ID, availability and, when tracked, the available quantity.
* When WordPress processes a personal data erasure request, the plugin queues a notice for the original Carrito Loop connection. When it sends the notice, it includes an event ID, the shopper's email address and, if available, their phone number and associated cart and order IDs. If a request needs manual reconciliation, the case details stay in WordPress. When you contact Carrito Loop support, share your store domain and the references shown in settings, such as the order numbers or case reference. Marking a case as resolved records your WordPress user ID and the time locally.

[Carrito Loop terms of service](https://carritoloop.com/terminos) | [Carrito Loop privacy policy](https://carritoloop.com/privacidad)

== Changelog ==

= 0.6.3 =
* Recovery links show saved products and ask the shopper to confirm before replacing their cart and coupons.
* Confirmations are tied to the saved cart and the shopper's WooCommerce session.

= 0.6.2 =
* Erasure requests are queued for the original Carrito Loop connection and retried if sending fails.
* You can now review unresolved erasure requests under WooCommerce → Carrito Loop. If the original connection cannot be used within a week, the plugin keeps a manual case. Contact support and mark the case as resolved once support confirms the outcome.

= 0.6.1 =
* Scope admin notices to the plugin settings and use a per-site signing key for checkout and recovery.

= 0.6.0 =
* First public release. Connect WooCommerce to Carrito Loop through guided pairing or a manual connection code.

== Upgrade Notice ==

= 0.6.3 =
Shoppers now confirm before a recovery link replaces their current cart.

= 0.6.2 =
Review unresolved erasure requests under WooCommerce → Carrito Loop. Some requests require help from Carrito Loop support.

= 0.6.1 =
Recovery links issued by earlier versions expire when you update.

= 0.6.0 =
First public release. Open WooCommerce → Carrito Loop to connect your store.
