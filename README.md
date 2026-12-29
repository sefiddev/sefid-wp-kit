# Sefid DCP for WooCommerce

The WordPress and WooCommerce plugin for [Sefid](https://sefid.dev), the AI chat assistant: an on-page chat widget, product sync for in-chat search, order tracking, and the live store for WooCommerce shops, spoken in [DCP](https://github.com/sefiddev/dcp) (the Duplex Commerce Protocol).

افزونه‌ی وردپرس و ووکامرس سفید.

## Install

1. Download the plugin from your Sefid panel, or this repository as a ZIP, and upload it in WordPress under Plugins › Add New › Upload.
2. Activate «Sefid DCP for WooCommerce».
3. Paste the public key and secret key from your Sefid panel and save.

Full description, requirements, what is sent where, and the changelog: [`readme.txt`](readme.txt); versions before 3.12.0: [`changelog.txt`](changelog.txt).

Three files here belong only to the copy a Sefid panel hands out and are not in the WordPress.org package: `includes/panel-copy.php`, `includes/updater.php` (that copy is updated by Sefid; one from WordPress.org is updated by WordPress.org) and `includes/languages.php` with `languages/`.

The terms and privacy policy of Sefid Iran in English: [`legal/sefid-iran.md`](legal/sefid-iran.md).

## The live store (DCP)

Your shop publishes a signed document at `/.well-known/open-action.json` and answers Sefid, and any agent you trust, with 16 tools over WooCommerce's own data:

| Tools | What they do |
|---|---|
| `products.search`, `products.get` (up to 20 at once), `products.related` | the catalog; a substitute for a product out of stock, cross-sells, similar |
| `cart.get`, `cart.add`, `cart.remove`, `cart.clear`, `cart.coupons` | the customer's own WooCommerce cart, with coupons checked by WooCommerce |
| `addresses.form`, `addresses.list`, `addresses.add` | your address form (your countries and states as lists) and the customer's saved addresses |
| `delivery.options`, `checkout.quote`, `checkout.start` | your shipping methods with their cost; a quote WooCommerce builds as a draft order and your shop signs; the order on exactly those terms, with your own payment page |
| `orders.mine` | the customer's orders, with typed totals, parcels and refunds |
| `signin.revoke` | the customer cuts an agent off at your shop |

## Security

- **Sealed, post-quantum.** Every message between your shop and an agent is encrypted and authenticated beyond TLS, with a hybrid X25519 + ML-KEM-768 handshake and Ed25519 + ML-DSA-65 signatures. Your keys stay on your server; the agent's key is pinned on first contact, and a change of key is taken only when the old key vouches for it.
- **Nothing kept per agent.** An agent carries its session as a sealed ticket; the ticket keys are random, one per hour, and erased after two days. Reads are not remembered; orders and new addresses run once, even when retried, and only with an idempotency key.
- **The customer decides.** An agent acts only for a customer signed in at your shop, may be limited to reading orders, and can be cut off. No card or payment detail ever passes through an agent: the customer pays on your own checkout page.
- **The secret key stays on your server.** No page prints it, the settings page included. The calls between your site and Sefid are signed in both directions, and a signed call is accepted once.
- **Your visitors do not wait.** Product, order and notice updates leave after the page has been sent, or with WP-Cron; if Sefid does not answer, the plugin stops calling for five minutes.
- **Nothing stays behind.** Deleting the plugin removes its options, keys, table, scheduled tasks and what it kept on accounts and products.

Not on WordPress? Any store can speak DCP with the Go, TypeScript or PHP SDK: [sefiddev/dcp](https://github.com/sefiddev/dcp).

## License

GPLv2 or later, like WordPress itself.
