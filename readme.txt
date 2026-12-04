=== Firux Pay for WooCommerce ===
Contributors: firuxpay
Tags: bre-b, colombia, payments, qr, woocommerce
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Bre-B payments in your Colombian store: customers pay from their bank app with a QR code or a key, and orders confirm automatically.

== Description ==

Firux Pay for WooCommerce adds Bre-B, the instant payment system of Colombia, to your checkout. Your customers pay from the app of any Colombian bank or digital wallet, and the order moves to "Processing" on its own as soon as the payment is confirmed.

The plugin is built for Colombian stores, so everything your customers and you see is in Spanish.

**How your customer pays, without leaving your store:**

* On a computer, they see a QR code and scan it with their bank app.
* On a phone, they see the Bre-B key, copy it with one tap and paste it in their bank app.
* The page updates by itself and says "¡Pago recibido!". When they come back from the bank app, it checks again right away.

**What makes it different:**

* **Connect with one button.** Log in to your Firux Pay account, authorize, and you are done. No API keys to copy and no webhooks to configure by hand.
* **Paid orders never get stuck as "pending".** Every payment is confirmed through four paths: the signed notification from Firux Pay, the payment page itself, a check every 5 minutes, and the "Check the payment now" button in the order.
* **QR code or key, depending on the device.** If your customer is going to pay from another device, they switch with one tap.
* **Test mode.** Connect in test mode, place an order and simulate the payment without moving money.
* **No customer data.** Firux Pay only receives the order number, the amount and the address of your store.
* **Compatible** with the block checkout and the classic checkout, and with WooCommerce High-Performance Order Storage (HPOS).

**What you need:**

* A Firux Pay account. If you do not have one, you create it while connecting.
* A store that sells in Colombian pesos (COP), served over https.
* Orders of COP 2,000 or more.

**Pricing:** the plugin is free. Each paid charge carries the fee of your Firux Pay plan, the same as your other charges. See the plans at [firux.co/precios](https://firux.co/precios).

== Installation ==

1. Install and activate the plugin. WooCommerce is required.
2. Go to WooCommerce → Settings → Payments → "Bre-B con Firux Pay".
3. Click "Conectar con Firux Pay" (Connect with Firux Pay). Log in to your Firux Pay account (or create one) and authorize.
4. You come back to WordPress with your store connected. Bre-B is now available at checkout.

To try it first, click "Conectar en modo de pruebas" (connect in test mode), place an order and click "Simular el pago" (simulate the payment) on the order page. When you are ready, click "Pasar a cobros reales" (switch to live payments).

== Frequently Asked Questions ==

= Where does the money go? =

Payments arrive through Bre-B at a key of a collection account held and managed by an authorized financial institution; Firux Pay is not the account holder. Your balance is shown in your Firux Pay dashboard, and you withdraw it to your bank account.

= What happens if the payment notification does not reach my store? =

The order is confirmed anyway. The payment page asks Firux Pay while your customer waits, and pending orders from the last 48 hours are checked every 5 minutes. Each order also has a "Revisar el pago ahora" (check the payment now) button.

= How long does my customer have to pay? =

With a QR code, the hold stock time of your store (WooCommerce → Settings → Products → Inventory), or one hour if it is not set. A Bre-B key lasts 15 minutes, and if it expires your customer gets a new one with one tap.

= Does it work with the block checkout? =

Yes. It works with the block checkout (the WooCommerce default) and with the classic checkout.

= What customer data does Firux Pay receive? =

None. Only the order number, the amount and the address of your store.

= How do I disconnect my store? =

Go to WooCommerce → Settings → Payments → "Bre-B con Firux Pay" and click "Desconectar" (disconnect). You can also disconnect it from your Firux Pay dashboard, in Settings → API.

== External services ==

This plugin connects to Firux Pay (https://firux.co), the service that creates the Bre-B charges and confirms the payments. Without a Firux Pay account the plugin cannot take payments.

* **When you connect your store:** the store manager is sent to https://firux.co/conectar/woocommerce with the address of the store, its name, and the return and notification addresses. Then the store calls https://api.firux.co/v1/oauth/store/token with the one-time code to receive its API key.
* **When a customer chooses Bre-B:** the store creates the charge at https://api.firux.co/v1/charges with the order number, the amount and the order ID. No customer data is sent.
* **While the customer pays, and every 5 minutes for pending orders:** the store checks the status of the charge at https://api.firux.co/v1/charges.
* **To know the per-charge limit of the account:** https://api.firux.co/v1/account, at most once every 10 minutes.
* **When you disconnect or delete the plugin:** https://api.firux.co/v1/connection.
* **Firux Pay sends signed payment notifications** to the /wp-json/firux-pay/v1/aviso address of the store.

Firux Pay terms of service: https://firux.co/terminos.html
Firux Pay privacy policy: https://firux.co/privacidad.html

The QR code is drawn in the browser with the QR Code Generator library by Kazuhiko Arase (MIT license), included in the plugin. That library does not call any service.

== Screenshots ==

1. Bre-B at the checkout of your store.
2. On a computer, your customer pays with a QR code without leaving your store.
3. On a phone, they copy the Bre-B key with one tap.
4. Your store connected to Firux Pay with one button.

== Changelog ==

= 1.0.0 =
* First release: Bre-B payments with a QR code or a key depending on the device, one-button connection, automatic confirmation through four paths, test mode, block and classic checkout, and HPOS.
