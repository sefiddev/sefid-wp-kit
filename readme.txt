=== Sefid Kit ===
Contributors: sefiddev
Tags: chatbot, ai assistant, woocommerce, live chat, product search
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 3.11.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add the Sefid AI assistant to your site: an on-page chat widget, product sync for in-chat search, and order tracking for WooCommerce stores.

== Description ==

Sefid Kit connects your WordPress or WooCommerce site to [Sefid](https://sefid.dev), a hosted AI assistant service. Once connected, a chat widget appears on your site and can answer questions about your business, search your products, and — for WooCommerce stores — tell a signed-in customer where their order is.

**What it does**

* **On-page chat widget.** One small asynchronous script; nothing blocks page rendering.
* **Product sync.** Your catalogue is sent to Sefid so the assistant can find and suggest real products instead of guessing. Field mapping is automatic. Changes go out the moment you save, and anything that fails to send is retried on its own until it lands.
* **Order tracking (optional, experimental).** Mirrors order status into Sefid so a signed-in customer can ask about their own order in the chat.
* **Customer notices (optional).** Your store can push a message into the on-page chat for a signed-in customer, including WooCommerce "note to customer" entries.

**How it is built**

* Every request to Sefid is signed with HMAC. Your secret key stays on your WordPress server and never reaches the browser.
* All outbound calls are non-blocking, with a circuit breaker: if Sefid is slow or unreachable, your site does not slow down.
* Small database footprint — one `sefid_kit` option row and a few expiring transients. No custom tables, no product meta, nothing written to your posts. Uninstalling removes all of it.

== External services ==

This plugin connects to **Sefid**, a third-party service operated by sefid.dev, which provides the AI assistant. The plugin is a client for that service and does not work without it.

Sefid runs in two regions, and your site talks to only one of them: the one your account belongs to. When you save your keys, the plugin asks each region once whether it knows them and keeps the one that does.

* **Sefid Iran:** api.sefid.dev (the plugin's calls) and sefid.dev (the widget script). Terms: https://sefid.dev/terms/ Privacy: https://sefid.dev/privacy/
* **Sefid Europe:** eu.sefid.dev (the plugin's calls and the widget script), hosted in the European Union. Terms: https://eu.sefid.dev/terms/ Privacy: https://eu.sefid.dev/privacy/

**When data is sent**

* When you save your connection keys: to verify them, and to find the region that knows them (each region is asked at most once).
* When a product is created, updated or deleted, if *Product sync* is enabled — so the assistant can search your catalogue.
* When an order changes status, if *Order tracking* is enabled.
* When your store sends a customer notice, if *Customer notices* is enabled.
* When a visitor opens the chat widget, their browser loads the widget script from sefid.dev and their messages are sent there to be answered.

**What is sent**

* Site URL and your public key on every request.
* With product sync: product name, description, price, stock, categories, images and permalink.
* With order tracking: order number, status and the customer identifier (mobile number or email) used to match the order to the person asking.
* With customer notices: the customer identifier and the message text your store provided.
* From the widget: the visitor's chat messages, and any contact details they choose to give.


You need a Sefid account to obtain the connection keys. Nothing is sent before you save your keys. Product sync is the service itself (the assistant answers from your catalogue) and is on once connected; you can switch it to live search in the settings. Customer notices are off until you turn them on.

== Installation ==

1. Install and activate the plugin.
2. Go to **Sefid** in the WordPress admin menu.
3. Paste the public key and secret key from your Sefid panel and save. The plugin finds your region (Iran or Europe) by itself.
4. The status line at the top of the settings page turns green once the connection is live. The first full catalogue sync then runs in the background.

If you downloaded the plugin from your own Sefid panel, the keys are already filled in and you can skip steps 3 and 4.

== Frequently Asked Questions ==

= Do I need a Sefid account? =

Yes. The plugin is a client for the Sefid service and needs connection keys from a Sefid account.

= Does it work with Sefid Europe and Sefid Iran? =

Yes, with either. You only paste your keys; the plugin finds which region they belong to and shows it next to "Connected".

= Does it work without WooCommerce? =

Yes. The chat widget works on any WordPress site. Product sync and order tracking need WooCommerce.

= Will it slow my site down? =

No. The widget is a single asynchronous script, and every call to Sefid is fire-and-forget with a circuit breaker, so an outage on our side cannot hold up your pages.

= What happens when I uninstall it? =

Every option, transient and scheduled task the plugin created is removed. Nothing is left behind in your database.

== Changelog ==

= 3.11.0 =
* Security on the standard road (DCP, Team Sefid decision 0257): Sefid's calls are signed with RFC 9421 HTTP Message Signatures (Ed25519), the way UCP and Web Bot Auth sign, and travel over the site's own TLS; the shop's key is published as a JWK. The person's identity, the quote and the receipt are JWS. No session and no ticket is kept for an agent. The sealed road of earlier versions still answers, so nothing stops working while Sefid moves.

= 3.10.0 =
* Security (DCP, Team Sefid decision 0256): the ticket keys that let Sefid carry its session are random, one per hour, kept as one small option and erased after two days, so a key leaked later opens no recorded traffic. An order and a new address are taken only with an idempotency key, and two copies of one order arriving together run once. JSON that two programs could read differently is refused. At most 30 handshakes a minute from one agent, counted before any post-quantum check. The shop's key can change without asking anyone: the old key vouches for the new one for a week.
* Delivery choices: the shipping methods WooCommerce has for the cart and the customer's address, with their cost; the chosen one becomes the order's shipping line (orders had none before).
* A signed quote: WooCommerce builds the order as a draft (coupons, taxes, fees, delivery, exactly as it will charge them) and the shop signs its terms; the customer's yes turns that draft into the order, on those terms only, and a quote is used once. One draft per customer, replaced by the next quote.
* Coupons on Sefid's cart, checked by WooCommerce, with a warning for each code that did not apply and 20 tries an hour per customer. Up to 20 products in one read, and related products (a substitute for one out of stock, cross-sells, similar).
* The customer can let an agent do less (read orders but not buy) and can cut one agent off at this shop (signin.revoke). Every refusal says whose move it is, and refusals about the cart or an order link to the shop's own cart page.
* Orders and carts carry their totals as typed lines (subtotal, delivery, discount, tax, fee, refunded); orders say where the parcel is and what was refunded, and link to their own page. Products carry every image. Consent (only for purposes the shop asks, through the sefid_dcp_consent_purposes filter) and attribution are kept with the order; the shop's return policies can be given through the sefid_dcp_policies filter.
* Fixed: uninstalling left the shop's DCP private keys in the database (BUG-0161); an order from the customer's saved WooCommerce address lost its state and country (BUG-0162).

= 3.9.0 =
* Your shop keeps no session and no sign-in for agents any more. An agent carries its own session as a sealed ticket that only your shop can open, and a signed-in buyer comes back as a sealed reference; nothing is written to your database for either.
* Searches, product views and order look-ups write nothing at all: only a request that changes something is remembered, for a few minutes, so that it can never run twice.

= 3.8.0 =
* Lighter on a small host. DCP's replay guard keeps each message's one-time number in a narrow table of its own and clears it after a few minutes, instead of two rows in the options table every page reads (about two million rows a day at a million requests). The post-quantum signing key is made only when something is signed, not on every request. Answers inside a sealed session no longer carry a second, text copy of their data.

= 3.7.0 =
* Your shop's address form for agents: the countries you ship to, WooCommerce's own address fields (in your shop's language, required as your checkout requires them) and each country's states, so an agent shows the buyer a list of states instead of a box to type in.
* An address saved from the chat keeps its state and country, and the order gets them.

= 3.6.0 =
* DCP 1.0's fast path: an agent opens a session and makes its first call in one round trip, with forward secrecy; a retried order runs once; several calls can go in one round trip; every confirmed order carries a receipt signed by your shop.
* The shop's protocol document is signed once a day instead of on every request, and carries an ETag: an agent that already has it gets a short «not changed» answer (about 0.3 kB instead of 9 kB), and the shop saves one post-quantum signature per request.

= 3.5.0 =
* Sefid now reaches your shop through Open Action (actions over MCP, github.com/sefiddev/open-action-protocol): one address, /wp-json/sefid/v1/open-action, with a signed discovery document. Security is post-quantum first on PHP 8.1 or later (Ed25519 + ML-DSA-65 signatures, X25519 + ML-KEM-768 sessions, every message sealed with AES-256-GCM); PHP 7.4 to 8.0 uses the classic keys.
* The shop's keys are made once on your site and never leave it; Sefid's key is checked from its signed document.
* The old signed /store/* routes are no longer registered; the same products, cart, addresses, orders and checkout work as before, through Open Action.

= 3.4.1 =
* Customer notices are off until you turn them on.
* Every signed call from Sefid is used once: a repeated request is refused, and its nonce is kept only after the signature checks.
* Only published products are read.

= 3.4.0 =
* The plugin's name is now "Sefid Kit" (it was "Sefid WP Kit"; WordPress.org does not allow "WP" in a plugin's name). Nothing else about it changes.
* Works with both Sefid regions, Iran and Europe: paste your keys and the plugin finds the region that knows them; the settings screen says which one it is connected to.
* Ready for the WordPress.org plugin directory: a copy from WordPress.org is updated by WordPress.org; only a copy downloaded from a Sefid panel checks Sefid for updates.

= 3.3.0 =
* The shop's abilities for AI assistants (WordPress 6.9+ Abilities API): product search and details for signed-in users; a customer's own orders, cart, addresses and checkout for that customer only. On by default; `define('SEFID_ABILITIES', false);` in wp-config.php turns them off.

= 3.2.1 =
* The plugin talks to Sefid on its own address (api.sefid.dev); product sync stays open while a site's address is checked.

= 3.2.0 =
* Your store can answer the chat live (stock, prices) instead of waiting for the next product sync, and push notices into the chat.

= 3.1.0 =
* Signing out of your shop now signs the customer out of the chat at once: the chat asks your shop who is signed in before every message (the proof lasts 10 minutes; it lasted 30 days).
* The chat reads a signed-in customer's own orders from your shop, read only (number, date, status, items, shipping, tracking fields), never your private notes.

= 3.0.2 =
* Local pickup: when your store offers "Local pickup" (or pickup locations), a customer who chooses it in the chat is no longer asked for a street address.
* Shipping prices in the chat are quoted for your store's own country (they were always quoted as if the store were in Iran).

= 3.0.1 =
* The first catalogue sync no longer "finishes" while Sefid is still refusing it (for example before the Sefid team has switched on your store's connection): the page is retried every five minutes and the sync continues by itself once the connection is on. Products waiting in the retry queue are kept the same way.
* Order tracking: an order in a custom status of your store (for example "sent") is reported as paid when WooCommerce counts it as paid, so the chat no longer says it awaits payment.

= 3.0.0 =
* Redesigned settings screen: plain language, one decision per line, readable at any age.
* Fully translatable, with a Persian translation included. Persian shows only when WordPress itself is in Persian; every other language sees English.
* Smarter product sync: a push that fails is queued and retried with a growing delay instead of being lost, and a failed catalogue page is repeated rather than skipped.
* Database footprint reduced to a single option row; the three older rows are migrated and removed on upgrade.
* Uninstall now clears legacy rows as well.

= 2.8.0 =
* Plugin slug changed to `sefid-kit`; the display name stays "Sefid WP Kit".
* Full external-service disclosure added to this readme.
