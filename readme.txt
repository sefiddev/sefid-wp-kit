=== Sefid DCP for WooCommerce ===
Contributors: sefiddev
Tags: chatbot, ai assistant, woocommerce, live chat, product search
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 3.14.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your store to Sefid, a hosted AI assistant: a chat on your site that finds products, follows orders and runs your own actions.

== Description ==

Sefid DCP for WooCommerce connects your WordPress or WooCommerce site to [Sefid](https://eu.sefid.dev), a hosted AI assistant service. A chat appears on your site. It answers questions about your business, finds your products and, for a customer who is signed in to your store, reads their own orders, fills their cart and takes them to your checkout.

The plugin and the service talk over [DCP](https://github.com/sefiddev/dcp), an open protocol for AI agents and online stores that Sefid publishes. Other agents that speak it can read what your store shows to everybody; the ones you let in can do more.

**What it does**

* **A chat on your pages.** One asynchronous script in the footer.
* **Your products in the chat.** Either kept in step with Sefid (after you save a product, its new version is sent in the background; what did not arrive is sent again), or asked live from your site each time.
* **The customer's own cart, addresses and orders,** for the customer who is signed in to your store. Orders are paid on your own payment page.
* **Customers known by their mobile number (optional, off by default).** A customer who confirms their number in the chat with a code can use the account that has it as its billing phone, without signing in to the store. A number that stands on two accounts opens neither.
* **Order tracking (optional, off by default).** Keeps the status of orders in Sefid. You switch it on in the settings; the Sefid account must have it too.
* **Notices to customers (optional, off by default).** The chat tells a customer how their order stands, and your store can put a message in the chat of a signed-in customer, a WooCommerce "note to customer" among them.
* **Your own actions.** Three are built in: `stock.notify` (the customer gets an e-mail once a product is back), `refund.request` (a note on the customer's own order for your team; nothing is refunded by itself) and `request.open` (an e-mail to your site's admin address). Other plugins add theirs with the `sefid_dcp_tools` filter. The customer confirms an action that changes something before it runs.

**How it is built**

* The secret key stays on your server. It is never printed in a page, the settings page included, and is stored as a WordPress option.
* The calls between your site and Sefid are signed, in both directions, and a signed call is accepted once.
* Your visitors do not wait for Sefid: product, order and notice updates leave after the page has been sent, or with WP-Cron. If Sefid does not answer, the plugin stops calling for five minutes.
* A person's data goes to the chat only after that person writes a message, and is signed in to your store or, if you switched that on, has confirmed their mobile number.
* WordPress abilities (WordPress 6.9 and later): once connected, the store's functions are also abilities, in REST too: the catalogue for any signed-in user; orders, cart, addresses and checkout for the signed-in customer's own. `define('SEFID_ABILITIES', false);` in wp-config.php leaves them out.
* One bundled library: [paragonie/pqcrypto_compat](https://github.com/paragonie/pqcrypto_compat) 0.3.5 (ISC licence), in includes/open-action/vendor, for post-quantum signatures.

== External services ==

This plugin is a client for **Sefid**, a third-party service run by the Sefid team (sefid.dev). The chat, its answers and the search behind them come from that service, and the plugin does nothing useful without a Sefid account. Before you save the keys of your account, the plugin sends nothing and adds nothing to your pages.

Sefid has two separate regions. Your site belongs to the one where your account is; when you save your keys, the plugin asks each region once whether it knows them, and from then on talks to that one only.

* **Sefid Europe:** eu.sefid.dev (the plugin's calls and the chat's script), hosted in the European Union. [Terms](https://eu.sefid.dev/terms/), [privacy](https://eu.sefid.dev/privacy/).
* **Sefid Iran:** api.sefid.dev (the plugin's calls and the chat's script) and sefid.dev. [Terms](https://sefid.dev/terms/), [privacy](https://sefid.dev/privacy/), both in Persian; [the same two texts in English](https://github.com/sefiddev/sefid-wp-kit/blob/main/legal/sefid-iran.md).

**From your server to Sefid**

* *When you save your keys, and when you open the plugin's settings page:* a signed "do you know this site?", with your site's address, to check the connection. The answer is kept for two minutes. If order tracking is on, the same question is asked before an order's news is sent. When you change where the chat reads products from, that choice is sent too.
* *When Sefid and your site talk, at most once an hour:* your site reads the document with Sefid's public keys at sefid.dev or eu.sefid.dev, to check the signature. Nothing about your site or its visitors is in that request.
* *When a product is published, changed or deleted, and once for the whole catalogue after you connect,* if products are kept in Sefid: the product's ID, name, descriptions, prices, currency, SKU, weight, stock status and quantity, categories, attributes, variations, one image's address, its page's address and up to 30 public custom fields. Fields that begin with an underscore are left out, and so are fields whose name looks like a secret or a purchase price. Drafts, private and password-protected products are never sent.
* *When an order changes its status,* if you switched order tracking on: the order's ID, status, total and tracking code, the names, quantities and prices of its items, and the billing phone number, so the chat can match it to its customer.
* *When an order that was made through the chat is paid or its payment fails:* the order's number, whether it was paid, the number of that chat and, after a failure, the address of its payment page.
* *When a cart that an AI agent filled for a guest becomes an order:* the cart's random number, the order's number, total and currency, and whether it is paid. No name, address, e-mail or phone number.
* *When your store sends a notice,* if you switched notices on: the notice's text and link, and the customer's phone number and/or e-mail address.

**From your visitor's browser to Sefid**

* *On every page where the chat is shown,* the browser loads the chat's script and settings from Sefid, with your site's public key. As with any file loaded from another server, Sefid then sees the visitor's IP address, their browser's name and the address of your site. A few entries in the browser's local storage remember the chat; it sets no advertising cookie.
* *When the visitor writes in the chat:* the messages, the address of the page and any contact details they choose to give. In the Iran region, what is typed in the chat's box during an open conversation is also shown to you, the site's owner, before it is sent.
* *When a signed-in customer writes in the chat:* the chat first asks your own site who they are, and passes on a signed proof that is valid for 10 minutes and holds their user ID, display name, phone number and e-mail address. Nothing about a signed-in visitor is sent when a page loads, and nothing is printed in the page, with one exception: if you switched notices on, the order-received page carries the order's number and whether it is paid, for the chat to show.
* *When a customer confirms their mobile number in the chat:* the number and the code they type. Your site is asked for their account only if you switched that on.

**When Sefid asks your site**

To answer a customer, Sefid calls your site's REST API with a signed request and receives what the question needs: products; and, for the customer who asked, that customer's own cart, saved addresses, delivery choices and orders. With the customer's yes it can also change their cart, save an address they gave and place an order with it; the order waits for payment on your own payment page. Before you save your keys, Sefid's calls are refused. An AI agent other than Sefid can read public products and your address form; it gets nothing else unless you let it in (see the FAQ).

== Installation ==

1. Install and activate the plugin.
2. Open **Sefid** in the WordPress admin menu.
3. Paste the public key and the secret key from your Sefid panel and save. The plugin finds your region by itself.
4. The line at the top of the page says "Connected". If your products are kept in Sefid, the first sync then runs in the background.

No account yet? You can make one at [eu.sefid.dev](https://eu.sefid.dev/add/) (Europe) or [sefid.dev](https://sefid.dev/add/) (Iran).

== Frequently Asked Questions ==

= Do I need a Sefid account? =

Yes. The plugin is a client for the Sefid service and needs the keys of a Sefid account. The service can be started free of charge and has paid plans. The plugin itself is complete: it has no paid version.

= Does it work without WooCommerce? =

Yes. The chat works on any WordPress site. Products, carts and orders need WooCommerce.

= Which region does my site talk to? =

The one your account belongs to, Europe or Iran. You only paste your keys; the plugin finds the region and shows it next to "Connected".

= Can an AI agent other than Sefid use my store? =

Any agent can read what is public (products and your address form), from your store's own address, once the plugin is on: the document at `/.well-known/open-action.json` says where. Prices come in the public shapes of DCP when your currency is an ISO 4217 one shown with its usual decimals; a store that sells in toman, or shows euros without cents, answers in Sefid's own format instead. How many pieces are left is told to Sefid only; others hear whether a product is in stock.

Carts, addresses and orders are for agents you let in. By default that is Sefid alone. To let another agent in, add the address of its DCP document in your theme's functions.php or a small plugin:

`add_filter('sefid_oa_agents', function ($agents) {
    $agents[] = 'https://agent.example/agent.json';
    return $agents;
});`

Your store reads the agent's key from that address and keeps it. **Let in only an agent you trust with your customers:** it tells your store which customer it acts for, by their verified phone number, and your store believes it. An order still needs the customer's yes and is paid on your own payment page. Remove the line and the agent is out at once. A customer can also cut an agent off for themselves.

To check what your store keeps of the protocol, run `dcp check https://your-shop.example` from [github.com/sefiddev/dcp](https://github.com/sefiddev/dcp).

= Will it slow my site down? =

The chat's script is asynchronous and does not hold up the page. Your server's calls to Sefid run after the page has been sent, or with WP-Cron. Two pages wait for an answer, for a few seconds at most: the plugin's own settings page, which checks the connection, and the saving of your keys.

= What does the plugin keep in my database? =

* Options: `sefid_kit` (your settings and keys) and a few that begin with `sefid_oa_` or `sefid_dcp_` (your store's DCP keys and the keys of the agents it has met), and short-lived transients.
* One small table, `{prefix}sefid_oa_seen`: the one-time numbers of signed calls, for a few minutes, so that none is used twice.
* On a customer's account, only if they used the chat for it: addresses they saved there, coupons on their cart and agents they cut off. On a product: who asked to hear when it is back. These are part of WordPress's personal data export and erasure.
* On an order that came through the chat: the chat it came from, the terms the customer agreed to and, for an agent's cart, which agent.

= What happens when I delete the plugin? =

Its options, transients, table, scheduled tasks and what it kept on accounts and products are removed. Orders are your store's records: they stay as they are, with the few notes above on the ones that came through the chat.

= Where is the source code? =

In the plugin itself: nothing in it is minified or compiled. The same code is on [GitHub](https://github.com/sefiddev/sefid-wp-kit).

== Changelog ==

= 3.14.0 =
* PHP 8.1 or later is needed.
* Calls from Sefid are refused until the keys of a Sefid account are saved.
* Three things wait for the owner's yes in the settings: orders sent as their status changes, notices in the chat, and a customer known by the mobile number they confirmed.
* An agent other than Sefid hears whether a product is in stock, not how many are left.
* Two copies of the plugin switched on together no longer stop the site: one runs, and WordPress says which.
* The secret key is no longer printed in the settings page. A field left empty keeps the saved key.
* Nothing waits for Sefid any more: product, order and notice updates leave after the page has been sent, or with WP-Cron.
* A signed request is accepted once for as long as its signature is valid, on every route, and its number is checked in one step.
* A variation you switched off, and a product with a password or whose parent is not published, is neither sent nor put in a cart.
* An own action that changes something is open only to Sefid and the agents you let in, never to an unknown caller. At most 30 requests an hour reach your admin address.
* A phone number that stands on two accounts signs nobody in through the chat.
* Coupon codes are limited to 20 tries an hour for a customer, the checkout included.
* E-mails about a product that is back go out in the background.
* An order made in the chat carries the delivery price of your own WooCommerce zones, your changes to the rates included.
* Switched off and on again, the plugin sends the catalogue from its start, so nothing that changed meanwhile is missed.
* WordPress's personal data export and erasure cover the addresses, coupons and cut-off agents a customer has.
* Deleting the plugin removes everything it kept outside your orders.
* Works, and says so, with WooCommerce's order tables (HPOS) and its cart and checkout blocks. Does nothing, quietly, when WooCommerce is off.

= 3.13.0 =
* An AI agent can fill a cart for somebody who is not signed in, and hand them your own checkout page with the same products in it. They give their address and pay there, as always. The lines wait a day under a random handle; nothing of the person is kept.
* When such a cart becomes an order, Sefid is told the order's number, its total and whether it is paid, so your panel shows which agent brought the sale. No name, address, email or phone goes with it.
* Prices say their currency in every answer, so an agent never has to guess it.
* A cart filled before the sign-in joins the customer's own cart after it.

= 3.12.0 =
* New name: Sefid DCP for WooCommerce. Option names, the REST namespace and every setting stay, so updating changes nothing for your store.
* Privacy: no visitor details on page load; a signed-in visitor's proof is asked only when they write in the chat.
* Security: each request nonce is kept 11 minutes and a request dated more than 60 seconds ahead is refused.
* Drafts, private, pending and password-protected products never leave the store, in every read and in the cart.
* Custom actions over DCP: stock.notify, refund.request and request.open built in, and the `sefid_dcp_tools` filter for your own.

Older versions: [changelog.txt](https://github.com/sefiddev/sefid-wp-kit/blob/main/changelog.txt).
