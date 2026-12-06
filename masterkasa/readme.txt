=== MasterKasa ===
Tags: prro, fiscal receipts, ukraine, woocommerce, cash register
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ukrainian fiscal receipts (PRRO) for WooCommerce orders and refunds through the MasterKit Kasa service.

== Description ==

MasterKasa (ПРРО для WooCommerce) issues Ukrainian fiscal receipts for WooCommerce orders and return receipts for refunds on a software cash register (PRRO) of the MasterKit Kasa service. The plugin is free; fiscal receipts are paid to MasterKit Kasa under its public offer.

* **Connect** in WooCommerce → MasterKasa: the Kasa page confirms your email and the offer, then the plugin creates a free test register. “Print test receipt” shows the whole path before you go fiscal.
* **Signing key and fiscal register.** The DepositSign key is connected on the Kasa page — the token and password never reach this site. The plugin checks the key in the tax cabinet and the tax service registry, files 20-ОПП, 1-ПРРО and 5-ПРРО, connects fiscal registers, opens and closes shifts, prints X and Z reports.
* **Receipts.** Manually (order screen, order list, bulk action) or automatically when the order is paid or completed; cash on delivery waits for completion. Items, shipping, fees, discounts, tax groups, UKTZED codes and excise stamps. Each receipt has a fixed ID, so a retry never creates a second one.
* **Refunds** with item quantities get a return receipt automatically.
* **Receipt log and card**: tabs, search, period, the receipt tape with its QR code, the tax service check link, what to fix, history.
* **Overview** with the most important notice, totals and Quick start; **Help** tab with search; Site Health checks.
<!-- billing:start -->
* **Balance** of MasterKit Kasa: price of the next receipt, payments and charges, invoices with the NBU payment QR code, low balance notice. With no money on the balance receipts wait and go out after the top-up.
<!-- billing:end -->
* **Orders in another currency** (optional): the receipt is issued in hryvnias at the official NBU rate.
* Optional: email the receipt to the customer, receipt links in WooCommerce emails and My account.
* HPOS, multisite (each site connects separately), English and Ukrainian.

Source code and issues: https://github.com/trademinister/masterkit-woocommerce-plugin

== External services ==

The plugin needs the MasterKit Kasa service (https://kasa-api.masterkit.ua) to register cash registers and issue fiscal receipts. Nothing is sent before you click “Connect to Kasa”. Terms (public offer): https://kasa.masterkit.ua/offer/ Privacy policy: https://kasa.masterkit.ua/privacy/

* **Connect page.** “Connect to Kasa”, “Connect again” and “Accept the new offer version” open https://kasa-api.masterkit.ua/connect in your browser with this site's URL and name, the plugin version, the interface language and one-time values (state, PKCE challenge). The email you type there goes only to Kasa.
* **Confirmation page.** Disconnecting, a new site address, a new access key and register keys are confirmed on https://kasa-api.masterkit.ua/connect/confirm (confirmation ID, return address, one-time state, language). The code from the letter or the DepositSign token and password are entered there and go only to Kasa.
* **API**, with the site's access key, after connecting: the shop name and store address; register, key and webhook setup; test receipts; signing key checks; tax service applications (J1391105: owner's full name, tax ID, role, phone; 20-ОПП: place of business, KATOTTG code and address; 1-ПРРО, 5-ПРРО); shift and tax group commands; read-only bookkeeping access; KATOTTG search (the letters you type). Order receipts: order number, items (name, quantity, price, discount, tax group, SKU, product code, barcode, UKTZED, excise stamps — as chosen in Settings), shipping, fees, payment kind and sum, gateway name and card transaction ID; with “Email the receipt to the customer” on, the billing email and first name. The plugin reads back the receipt links, text and QR code, the email delivery status (every 2 minutes for up to 24 hours), and the offer status (daily).
<!-- billing:start -->
* **Balance.** Every 15 minutes, a minute after fiscal receipts, after Kasa notifications and on “Refresh” the plugin reads the balance, the period, the balance journal and invoices; “Create invoice” sends the amount you enter, saving the low balance threshold sends the threshold.
<!-- billing:end -->
* **Webhook (incoming).** On a public https site the plugin registers its REST address (/wp-json/masterkasa/v1/kasa/<random token>) in Kasa; Kasa sends notifications about receipts, the offer and the balance, each checked with an HMAC signature.
* **Site Health** requests https://kasa-api.masterkit.ua/health/live and one read-only request with the site key, only when connected.
* **National Bank of Ukraine** (https://bank.gov.ua). Only when “Orders in another currency” is on and an order is not in hryvnias: one request per currency and day to https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange with the currency code and date. Nothing about the order or the customer is sent. Open data terms: https://bank.gov.ua/ua/open-data/api-dev

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Recommended: add `define( 'MASTERKASA_KEY', '<random string of 32+ characters>' );` to wp-config.php before connecting (otherwise the keys are encrypted with a key derived from AUTH_KEY and SECURE_AUTH_KEY).
3. Open WooCommerce → MasterKasa and click “Connect to Kasa”. Confirm your email on the Kasa page with the code from the letter and accept the offer.
4. Back on the site, setup finishes by itself; click “Print test receipt”. Test receipts are free and not sent to the tax service.
5. If DISABLE_WP_CRON is set, run wp-cron.php from the system cron every minute: setup and receipts run in Action Scheduler.

== Frequently Asked Questions ==

= Do I need a MasterKit Kasa account? =

No separate sign-up: “Connect to Kasa” creates it with your email. The test register and its receipts are free.

= What do I need for fiscal receipts? =

A DepositSign signing key of the business owner and a fiscal register. The Signing keys and Registers tabs walk through the key, the tax service applications and the register.

= What happens when the balance runs out? =

Receipts wait (“Waiting for a top-up”) for up to 30 days and go out with the same receipt ID after the payment arrives. Nothing in the plugin is locked.

= What happens after a site move or copy? =

The keys are bound to the site address. MasterKasa pauses receipts and asks whether it is the same site (confirm on the Kasa page) or a copy (remove the keys from the copy only).

= Partial refund without items? =

It is marked “Needs review”: delete the refund and create it again with quantities.

== Screenshots ==

1. Overview: notice, active register, totals and Quick start.
2. Receipt log with tabs, search and period.
3. Receipt card: the receipt tape with QR code, status and history.
4. Settings: payment methods, tax groups and receipt options.
5. Registers: active register, shift and X/Z reports.
<!-- billing:start -->
6. Balance of MasterKit Kasa and invoices.
<!-- billing:end -->

== Privacy ==

For each receipt the store sends Kasa the order number, items, prices, discounts, taxes and the payment method; the fiscal receipt contains no customer name or address. If receipts are emailed, the billing email and first name are sent too. Tools → Export / Erase Personal Data include the customer's MasterKasa receipts; erasing removes the name and email, the fiscal receipts stay as accounting documents (Tax Code of Ukraine, art. 44).

== Uninstall ==

“Disconnect from Kasa” revokes the site keys in Kasa (confirmed on the Kasa page). Deleting the plugin does not contact Kasa: it erases the Kasa keys stored on the site and cancels the background tasks; tables, settings and product fields stay, so orders keep their receipts.

== Changelog ==

= 1.0.0 - 2026-11-20 =
* First public release on WordPress.org. Full history: changelog.txt.
