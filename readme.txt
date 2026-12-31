=== Esszakaria COD Verification and Cart Recovery for WooCommerce ===
Contributors: esszakaria
Tags: woocommerce, whatsapp, cash on delivery, cod, abandoned cart
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Confirm Cash on Delivery orders via WhatsApp, recover abandoned carts, and flag suspicious repeat orders. Arabic, French and English templates.

== Description ==

Esszakaria COD Verification and Cart Recovery helps WooCommerce stores that sell with Cash on Delivery (COD) confirm orders before shipping and spot suspicious repeat orders. The suspicious-order flag only means the same phone number placed several orders within 24 hours; it does not by itself prove an order is fake, so review flagged orders before shipping.

When a customer places a COD order, the plugin adds an order note with a WhatsApp click-to-chat link. You tap the link, WhatsApp opens with a ready message containing secure Confirm and Cancel links, and you send it to the customer. When the customer taps Confirm, the order moves to Processing automatically. When they tap Cancel, the order is cancelled and you save the shipping cost.

No WhatsApp API, no external service, and no automatic sending: messages are sent by you from your own WhatsApp, so there are no per-message fees.

**Features**

* Secure confirm/cancel links per COD order (hashed token, configurable expiry)
* Confirmation status badge in the WooCommerce orders list (Pending / Confirmed / Cancelled)
* Ready-to-send WhatsApp message added as an order note
* Arabic, French and English message templates, fully editable
* Placeholders: {name} {order_id} {total} {confirm_url} {cancel_url} {cart_url}
* Abandoned cart capture at checkout (email/phone) with a WhatsApp recovery link in admin
* Suspicious order flag when the same phone places many orders in 24 hours
* Shipped message link added when an order is completed
* Default country code handling for local phone numbers (for example 06... in Morocco)
* HPOS (custom order tables) compatible
* No external API calls and no tracking

**Who is it for?**

Stores in Morocco, Algeria, Tunisia, Egypt, Saudi Arabia, UAE and other COD markets where customers confirm orders on WhatsApp before shipping.

== Installation ==

1. Install and activate WooCommerce.
2. Upload the plugin via Plugins > Add New > Upload Plugin, or install it from the WordPress.org directory.
3. Activate "Esszakaria COD Verification and Cart Recovery for WooCommerce".
4. Go to WooCommerce > Esszakaria COD and set your store WhatsApp number, country code and template language.
5. Make sure Cash on Delivery is enabled in WooCommerce > Settings > Payments.
6. Place a test COD order and open the order in admin to see the WhatsApp confirmation link in the order notes.

== Frequently Asked Questions ==

= Does this plugin send WhatsApp messages automatically? =

No. It creates click-to-chat (wa.me) links with a prefilled message. You review and send each message from your own WhatsApp. This keeps you in control and there are no API fees. As with any messaging, follow WhatsApp's terms of service; no plugin can guarantee the status of your WhatsApp account.

= Do I need a WhatsApp Business API account? =

No. A normal WhatsApp or WhatsApp Business app number is enough.

= What happens when the customer confirms? =

The order status changes to Processing and a note is added to the order. If the customer cancels, the order is cancelled.

= Are the confirm links secure? =

Yes. Each order gets a random token; only its SHA-256 hash is stored. Links expire after the number of hours you set (48 by default) and can only be used once.

= Which languages are supported? =

Built-in templates in Arabic, French and English. You can edit every template and use placeholders.

= Does it work with HPOS? =

Yes, compatibility with WooCommerce custom order tables is declared.

= What data is stored? =

Confirmation status on orders, and abandoned checkout email/phone with cart total in a plugin table so you can recover the cart. Data is deleted when you uninstall the plugin. Nothing is sent to external servers.

== Screenshots ==

1. Settings page with templates in Arabic, French and English.
2. Orders list with COD confirmation badges.
3. WhatsApp confirmation message with secure confirm and cancel links.
4. Abandoned carts list with WhatsApp recovery buttons.

== Changelog ==

= 1.0.1 =
* Renamed for a distinctive directory name, clarified suspicious-order wording, and removed an unnecessary translation-loading call.

= 1.0.0 =
* Initial release: COD order confirmation via WhatsApp click-to-chat, abandoned cart capture, suspicious order flag, shipped message link, Arabic/French/English templates.
